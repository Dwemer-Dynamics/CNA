<?php
declare(strict_types=1);

namespace CNA\Data;

use RuntimeException;

/**
 * RFC-6902 JSON Patch + RFC-6901 JSON Pointer implementation used to apply
 * canonical errata overlays (data/errata/E-*.json) onto base tables (data/tables/*.json).
 */
final class ErrataPatcher
{
    /**
     * Applies an ordered list of RFC-6902 patch operations to a decoded JSON document.
     *
     * @param array<mixed> $document
     * @param array<int, array<string, mixed>> $patches
     * @return array<mixed>
     */
    public static function apply(array $document, array $patches): array
    {
        $result = $document;
        foreach ($patches as $index => $patch) {
            if (!is_array($patch)) {
                throw new RuntimeException("Patch at index {$index} is not an object.");
            }
            $result = self::applyOp($result, $patch);
        }
        return $result;
    }

    /**
     * Applies a single RFC-6902 operation ('add', 'remove', 'replace', 'test').
     *
     * @param array<mixed> $document
     * @param array<string, mixed> $op
     * @return array<mixed>
     */
    public static function applyOp(array $document, array $op): array
    {
        $action = $op['op'] ?? null;
        $path = $op['path'] ?? null;

        if (!is_string($action) || !is_string($path)) {
            throw new RuntimeException('JSON Patch operation requires string "op" and "path".');
        }

        $tokens = self::parsePointer($path);
        if ($tokens === []) {
            if ($action === 'replace' || $action === 'add') {
                if (!array_key_exists('value', $op) || !is_array($op['value'])) {
                    throw new RuntimeException("Root '{$action}' requires an array value.");
                }
                return $op['value'];
            }
            throw new RuntimeException("Unsupported root patch operation '{$action}'.");
        }

        $leaf = array_pop($tokens);
        $cursor = &$document;

        foreach ($tokens as $depth => $token) {
            if (!is_array($cursor)) {
                throw new RuntimeException("Non-container encountered at depth {$depth} for path '{$path}'.");
            }
            $resolvedKey = self::resolveKey($cursor, $token, $path, false);
            if (!array_key_exists($resolvedKey, $cursor)) {
                throw new RuntimeException("Missing intermediate key '{$token}' for path '{$path}'.");
            }
            $cursor = &$cursor[$resolvedKey];
        }

        if (!is_array($cursor)) {
            throw new RuntimeException("Target parent is not a container for path '{$path}'.");
        }

        $isList = array_is_list($cursor);

        switch ($action) {
            case 'add':
                if (!array_key_exists('value', $op)) {
                    throw new RuntimeException("Patch 'add' missing value at '{$path}'.");
                }
                $value = $op['value'];
                if ($isList && ($leaf === '-' || self::isCanonicalIndex($leaf))) {
                    if ($leaf === '-') {
                        $cursor[] = $value;
                    } else {
                        $idx = (int) $leaf;
                        if ($idx < 0 || $idx > count($cursor)) {
                            throw new RuntimeException("List insert index {$idx} out of bounds at '{$path}'.");
                        }
                        array_splice($cursor, $idx, 0, [$value]);
                    }
                } else {
                    $key = self::resolveKey($cursor, $leaf, $path, true);
                    $cursor[$key] = $value;
                }
                break;

            case 'replace':
                if (!array_key_exists('value', $op)) {
                    throw new RuntimeException("Patch 'replace' missing value at '{$path}'.");
                }
                $key = self::resolveKey($cursor, $leaf, $path, false);
                if (!array_key_exists($key, $cursor)) {
                    throw new RuntimeException("Patch 'replace' target does not exist at '{$path}'.");
                }
                $cursor[$key] = $op['value'];
                break;

            case 'remove':
                $key = self::resolveKey($cursor, $leaf, $path, false);
                if (!array_key_exists($key, $cursor)) {
                    throw new RuntimeException("Patch 'remove' target does not exist at '{$path}'.");
                }
                if ($isList && is_int($key)) {
                    array_splice($cursor, $key, 1);
                } else {
                    unset($cursor[$key]);
                }
                break;

            case 'test':
                if (!array_key_exists('value', $op)) {
                    throw new RuntimeException("Patch 'test' missing value at '{$path}'.");
                }
                $key = self::resolveKey($cursor, $leaf, $path, false);
                if (!array_key_exists($key, $cursor) || $cursor[$key] !== $op['value']) {
                    throw new RuntimeException("Patch 'test' failed at '{$path}'.");
                }
                break;

            default:
                throw new RuntimeException("Unsupported JSON Patch op '{$action}' at '{$path}'.");
        }

        unset($cursor);
        return $document;
    }

    /**
     * Parses an RFC-6901 JSON Pointer into unescaped reference tokens.
     *
     * @return string[]
     */
    public static function parsePointer(string $pointer): array
    {
        if ($pointer === '') {
            return [];
        }
        if ($pointer[0] !== '/') {
            throw new RuntimeException("Invalid JSON Pointer (must start with '/'): '{$pointer}'.");
        }
        $parts = explode('/', substr($pointer, 1));
        return array_map(
            static fn(string $token): string => str_replace(['~1', '~0'], ['/', '~'], $token),
            $parts
        );
    }

    /**
     * Resolves a JSON Pointer token against a PHP array (handling numeric keys in associative objects
     * such as close-assault-results' "10" alongside sequential lists).
     *
     * @param array<mixed> $container
     */
    private static function resolveKey(array $container, string $token, string $fullPath, bool $forAdd): int|string
    {
        if (array_is_list($container)) {
            if (!self::isCanonicalIndex($token)) {
                if ($forAdd) {
                    return $token;
                }
                throw new RuntimeException("Invalid list index '{$token}' at '{$fullPath}'.");
            }
            return (int) $token;
        }

        if (array_key_exists($token, $container)) {
            return $token;
        }
        if (preg_match('/^-?(0|[1-9][0-9]*)$/', $token) === 1) {
            $intKey = (int) $token;
            if (array_key_exists($intKey, $container)) {
                return $intKey;
            }
        }
        return $token;
    }

    private static function isCanonicalIndex(string $token): bool
    {
        return $token === '0' || preg_match('/^[1-9][0-9]*$/', $token) === 1;
    }
}
