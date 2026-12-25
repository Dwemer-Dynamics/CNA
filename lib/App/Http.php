<?php
declare(strict_types=1);

namespace CNA\App;

final class Http
{
    public const DEFAULT_MAX_JSON_BYTES = 1048576; // 1 MiB

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $extraHeaders
     */
    public static function sendJson(int $status, array $payload, array $extraHeaders = []): never
    {
        if (PHP_SAPI !== 'cli') {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
            if (!isset($extraHeaders['Cache-Control'])) {
                header('Cache-Control: no-store');
            }
            foreach ($extraHeaders as $k => $v) {
                header("{$k}: {$v}");
            }
        }
        echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
        exit(PHP_SAPI === 'cli' && $status >= 400 ? 1 : 0);
    }

    /**
     * @param array<string, string> $extraHeaders
     */
    public static function ok(mixed $data = null, int $status = 200, array $extraHeaders = []): never
    {
        self::sendJson($status, ['ok' => true, 'data' => $data], $extraHeaders);
    }

    public static function fail(int $status, string $code, string $message): never
    {
        self::sendJson($status, [
            'ok' => false,
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ]);
    }

    /**
     * Sends a cacheable JSON payload with ETag/304 support and optional gzip encoding.
     *
     * @param array<string, mixed> $payload
     */
    public static function sendEtagJson(array $payload, string $etag, int $maxAge = 3600): never
    {
        $quoted = '"' . trim($etag, '"') . '"';
        $ifNoneMatch = trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));

        if (PHP_SAPI !== 'cli' && $ifNoneMatch !== '' && ($ifNoneMatch === $quoted || $ifNoneMatch === 'W/' . $quoted)) {
            http_response_code(304);
            header('ETag: ' . $quoted);
            header("Cache-Control: public, max-age={$maxAge}");
            exit(0);
        }

        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            self::fail(500, 'encoding_error', 'Failed to encode JSON response.');
        }

        if (PHP_SAPI !== 'cli') {
            http_response_code(200);
            header('Content-Type: application/json; charset=utf-8');
            header('ETag: ' . $quoted);
            header("Cache-Control: public, max-age={$maxAge}");
            header('Vary: Accept-Encoding');

            $accept = (string) ($_SERVER['HTTP_ACCEPT_ENCODING'] ?? '');
            if (str_contains($accept, 'gzip') && function_exists('gzencode')) {
                $compressed = gzencode($json, 6);
                if ($compressed !== false) {
                    header('Content-Encoding: gzip');
                    header('Content-Length: ' . strlen($compressed));
                    echo $compressed;
                    exit(0);
                }
            }
            header('Content-Length: ' . strlen($json));
        }

        echo $json;
        exit(0);
    }

    /**
     * @return array<string, mixed>
     */
    public static function readJsonBody(int $maxBytes = self::DEFAULT_MAX_JSON_BYTES): array
    {
        if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > $maxBytes) {
            self::fail(413, 'too_large', 'Request body is too large.');
        }
        $raw = file_get_contents('php://input', false, null, 0, $maxBytes + 1);
        if ($raw === false || strlen($raw) > $maxBytes) {
            self::fail(413, 'too_large', 'Request body is too large.');
        }
        if (trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || array_is_list($decoded)) {
            self::fail(400, 'bad_json', 'Request body must be a JSON object.');
        }
        return $decoded;
    }

    public static function startSession(): void
    {
        if (PHP_SAPI === 'cli' || session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        session_name('CNA_SESS');
        session_set_cookie_params([
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        @session_start();
    }

    public static function csrfToken(): string
    {
        self::startSession();
        if (!isset($_SESSION['cna_csrf']) || !is_string($_SESSION['cna_csrf']) || strlen($_SESSION['cna_csrf']) < 32) {
            $_SESSION['cna_csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['cna_csrf'];
    }

    /**
     * Validates either "Authorization: Bearer <token>" or "X-CSRF-Token: <session token>".
     *
     * @param array<string, mixed> $config
     */
    public static function requireAuth(array $config): void
    {
        $expectedToken = (string) ($config['token'] ?? '');
        $authHeader = self::header('authorization');
        if ($authHeader !== '' && str_starts_with($authHeader, 'Bearer ')) {
            $given = substr($authHeader, 7);
            if ($expectedToken !== '' && hash_equals($expectedToken, $given)) {
                return;
            }
            self::fail(401, 'unauthorized', 'Invalid bearer token.');
        }

        self::startSession();
        $csrfHeader = self::header('x-csrf-token');
        $sessionToken = $_SESSION['cna_csrf'] ?? '';
        if ($csrfHeader !== '' && is_string($sessionToken) && $sessionToken !== '' && hash_equals($sessionToken, $csrfHeader)) {
            return;
        }

        self::fail(401, 'unauthorized', 'Missing or invalid authentication token (provide X-CSRF-Token or Authorization: Bearer).');
    }

    public static function requireMethod(string $method): void
    {
        if (PHP_SAPI !== 'cli' && strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== strtoupper($method)) {
            self::fail(405, 'method_not_allowed', "Use {$method}.");
        }
    }

    public static function requireId(mixed $value, string $field, int $min = 1, int $max = 96): string
    {
        if (!is_string($value) || preg_match('/^[A-Za-z0-9_.:-]{' . $min . ',' . $max . '}$/', $value) !== 1) {
            self::fail(400, 'bad_request', "{$field} must be {$min}-{$max} characters of A-Z a-z 0-9 _ . : -");
        }
        return $value;
    }

    public static function requireText(mixed $value, string $field, int $max = 4000): string
    {
        $clean = is_string($value) ? trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', ' ', $value)) : '';
        if ($clean === '' || mb_strlen($clean) > $max) {
            self::fail(400, 'bad_request', "{$field} must be 1-{$max} characters.");
        }
        return $clean;
    }

    public static function header(string $name): string
    {
        $lower = strtolower($name);
        $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', $lower));
        if (isset($_SERVER[$serverKey]) && is_string($_SERVER[$serverKey])) {
            return trim($_SERVER[$serverKey]);
        }
        if (function_exists('getallheaders')) {
            $all = getallheaders();
            if (is_array($all)) {
                foreach ($all as $k => $v) {
                    if (strtolower((string) $k) === $lower && is_string($v)) {
                        return trim($v);
                    }
                }
            }
        }
        return '';
    }
}
