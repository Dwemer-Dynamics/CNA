<?php
declare(strict_types=1);

namespace CNA\App;

use RuntimeException;

/**
 * Safely writes editable dashboard settings into config/config.php using an
 * advisory lockfile, atomic temp-file replacement, and permission preservation.
 * Secrets (token, database) are immutable through this writer.
 */
final class ConfigWriter
{
    public const EDITABLE_KEYS = ['llm', 'worker', 'app'];
    public const MAX_BYTES = 262144;

    /**
     * @return string[] Empty list means config saving should succeed.
     */
    public static function writeProblems(?string $path = null): array
    {
        $file = $path ?? Config::path();
        clearstatcache();
        $dir = dirname($file);

        if (is_link($file) || is_link($dir)) {
            return ['The config path is a symbolic link; atomic replacement requires a regular file.'];
        }
        if (!is_file($file)) {
            return ['The config file does not exist yet.'];
        }

        $problems = [];
        if (!is_readable($file)) {
            $problems[] = 'The server cannot read config/config.php.';
        }
        if (!is_writable($file)) {
            $problems[] = 'The server cannot write config/config.php.';
        }
        if (!is_writable($dir) || !is_executable($dir)) {
            $problems[] = 'The server cannot create lock/temp files in config/.';
        }

        $lock = $file . '.lock';
        if (is_link($lock) || (file_exists($lock) && !is_file($lock))) {
            $problems[] = 'The config lock file is not a regular file.';
        } elseif (is_file($lock) && (!is_readable($lock) || !is_writable($lock))) {
            $problems[] = 'The server cannot read/write the config lock file.';
        }

        $inPlaceNeeded = false;
        if (function_exists('posix_geteuid')) {
            $uid = posix_geteuid();
            $owner = fileowner($file);
            if ($owner !== false && $owner !== $uid && $uid !== 0) {
                // Allow group-writable in-place update under advisory lock (preserves dwemer:www-data ownership)
                $inPlaceNeeded = true;
            }
            $group = filegroup($file);
            if (!$inPlaceNeeded && $group !== false && $uid !== 0 && !self::groupKept($dir, $group)) {
                $problems[] = 'The server process cannot preserve the group of config/config.php.';
            }
        }

        return $problems;
    }

    /**
     * Atomically updates editable sections of config/config.php.
     *
     * @param callable(array<string, mixed>): array<string, mixed> $change
     * @return array<string, mixed>
     */
    public static function update(callable $change, ?string $path = null): array
    {
        $file = $path ?? Config::path();
        $problems = self::writeProblems($file);
        if ($problems !== []) {
            throw new RuntimeException(implode(' ', $problems) . ' Nothing was saved.');
        }

        $dir = dirname($file);
        $lockPath = $file . '.lock';
        $lock = @fopen($lockPath, 'c');
        if ($lock === false) {
            throw new RuntimeException('Could not open config lock file. Nothing was saved.');
        }

        if (function_exists('posix_geteuid')) {
            $lockStat = fstat($lock);
            $fileOwner = fileowner($file);
            $fileGroup = filegroup($file);
            if (is_array($lockStat) && posix_geteuid() === 0 && $fileOwner !== false && $lockStat['uid'] !== $fileOwner) {
                @chown($lockPath, $fileOwner);
                if ($fileGroup !== false) {
                    @chgrp($lockPath, $fileGroup);
                }
            }
            if (is_array($lockStat)
                && ($lockStat['uid'] === posix_geteuid() || posix_geteuid() === 0)
                && ($lockStat['mode'] & 0777) !== 0660) {
                @chmod($lockPath, 0660);
            }
        }

        $temp = null;
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException('Could not acquire config lock. Nothing was saved.');
            }

            $old = self::readFresh($file);
            $new = $change($old);

            if (!is_array($new) || !self::isPlain($new)) {
                throw new RuntimeException('Updated config contains non-serializable values. Nothing was saved.');
            }

            $allKeys = array_unique(array_merge(array_keys($old), array_keys($new)));
            foreach ($allKeys as $key) {
                if (!in_array($key, self::EDITABLE_KEYS, true) && ($old[$key] ?? null) !== ($new[$key] ?? null)) {
                    throw new RuntimeException("Config key '{$key}' cannot be modified from the dashboard. Nothing was saved.");
                }
            }

            if ($new === $old) {
                return $old;
            }

            $stat = stat($file);
            if ($stat === false) {
                throw new RuntimeException('Could not stat existing config file. Nothing was saved.');
            }

            $code = "<?php\ndeclare(strict_types=1);\n\n"
                . "// Private CNA server settings. Never commit this file.\n"
                . "// Updated via ConfigWriter; see config/config.example.php for reference.\n\n"
                . 'return ' . var_export($new, true) . ";\n";

            [$temp, $handle] = self::createTemp($dir);
            $written = fwrite($handle, $code);
            $synced = fflush($handle) && (!function_exists('fsync') || fsync($handle));
            fclose($handle);

            if ($written !== strlen($code) || !$synced) {
                throw new RuntimeException('Could not write temporary config file. Nothing was saved.');
            }

            clearstatcache(true, $temp);
            $inPlace = function_exists('posix_geteuid')
                && posix_geteuid() !== 0
                && $stat['uid'] !== posix_geteuid();

            if (!$inPlace && function_exists('posix_geteuid')) {
                if (!@chmod($temp, $stat['mode'] & 0777)
                    || (filegroup($temp) !== $stat['gid'] && !@chgrp($temp, $stat['gid']))
                    || (posix_geteuid() === 0 && !@chown($temp, $stat['uid']))) {
                    throw new RuntimeException('Could not preserve config permissions. Nothing was saved.');
                }
                clearstatcache(true, $temp);
                if (fileowner($temp) !== $stat['uid']
                    || filegroup($temp) !== $stat['gid']
                    || (fileperms($temp) & 0777) !== ($stat['mode'] & 0777)) {
                    throw new RuntimeException('Config owner/group/mode mismatch. Nothing was saved.');
                }
            }

            if (function_exists('opcache_invalidate')) {
                opcache_invalidate($temp, true);
            }
            if ((include $temp) !== $new) {
                throw new RuntimeException('Config verification read-back failed. Nothing was saved.');
            }

            if ($inPlace) {
                $dst = @fopen($file, 'r+b');
                if ($dst === false) {
                    throw new RuntimeException('Could not open config/config.php for in-place update. Nothing was saved.');
                }
                $okTrunc = ftruncate($dst, 0);
                rewind($dst);
                $dstWritten = fwrite($dst, $code);
                $dstSynced = fflush($dst) && (!function_exists('fsync') || fsync($dst));
                fclose($dst);
                if (!$okTrunc || $dstWritten !== strlen($code) || !$dstSynced) {
                    throw new RuntimeException('Could not write config/config.php in place. Nothing was saved.');
                }
            } else {
                if (!rename($temp, $file)) {
                    throw new RuntimeException('Could not atomically replace config/config.php. Nothing was saved.');
                }
                $temp = null;
            }
            if (function_exists('opcache_invalidate')) {
                opcache_invalidate($file, true);
            }

            return $new;
        } finally {
            if ($temp !== null && is_file($temp)) {
                @unlink($temp);
            }
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public static function validateUrl(mixed $value): ?string
    {
        $url = is_string($value) ? trim($value) : '';
        if ($url === '') {
            return '';
        }
        $parts = parse_url($url);
        if (strlen($url) > 300
            || preg_match('/[\s\x00-\x1F\x7F]/', $url) === 1
            || !is_array($parts)
            || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            || ($parts['host'] ?? '') === ''
            || isset($parts['user'])
            || isset($parts['pass'])
            || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }
        return $url;
    }

    public static function validateModel(mixed $value, bool $allowEmpty = true): ?string
    {
        $name = is_string($value) ? trim($value) : '';
        if ($name === '') {
            return $allowEmpty ? '' : null;
        }
        return strlen($name) <= 160 && preg_match('/^[A-Za-z0-9_.:\/@+-]+$/D', $name) === 1 ? $name : null;
    }

    public static function validateSecret(mixed $value): ?string
    {
        $secret = is_string($value) ? trim($value) : '';
        if ($secret === '') {
            return '';
        }
        return preg_match('/^[\x21-\x7E]{1,512}$/D', $secret) === 1 ? $secret : null;
    }

    public static function validateInt(mixed $value, int $min, int $max): ?int
    {
        if (is_int($value)) {
            return ($value >= $min && $value <= $max) ? $value : null;
        }
        if (is_string($value) && preg_match('/^-?\d{1,8}$/D', trim($value)) === 1) {
            $n = (int) trim($value);
            return ($n >= $min && $n <= $max) ? $n : null;
        }
        return null;
    }

    private static function groupKept(string $dir, int $gid): bool
    {
        if (!function_exists('posix_getegid') || !function_exists('posix_getgroups')) {
            return true;
        }
        if ($gid === posix_getegid() || in_array($gid, posix_getgroups(), true)) {
            return true;
        }
        $mode = fileperms($dir);
        return $mode !== false && ($mode & 02000) !== 0 && filegroup($dir) === $gid;
    }

    /**
     * @return array<string, mixed>
     */
    private static function readFresh(string $file): array
    {
        clearstatcache(true, $file);
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($file, true);
        }
        $size = filesize($file);
        if ($size === false || $size > self::MAX_BYTES) {
            throw new RuntimeException('Config file is missing or exceeds max size.');
        }
        $config = require $file;
        if (!is_array($config)
            || !is_string($config['token'] ?? null)
            || strlen($config['token']) < 16
            || str_contains($config['token'], 'CHANGE_ME')) {
            throw new RuntimeException('Config file is not a valid CNA config.');
        }
        return $config;
    }

    private static function isPlain(mixed $value): bool
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                if (!self::isPlain($item)) {
                    return false;
                }
            }
            return true;
        }
        return $value === null || is_scalar($value);
    }

    /**
     * @return array{0: string, 1: resource}
     */
    private static function createTemp(string $dir): array
    {
        for ($i = 0; $i < 5; $i++) {
            $temp = $dir . '/.config-' . bin2hex(random_bytes(8)) . '.php';
            $oldUmask = umask(077);
            $handle = @fopen($temp, 'xb');
            umask($oldUmask);
            if ($handle !== false) {
                return [$temp, $handle];
            }
        }
        throw new RuntimeException('Could not create temporary config file. Nothing was saved.');
    }
}
