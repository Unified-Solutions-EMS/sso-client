<?php

declare(strict_types=1);

namespace Unified\SsoClient\Health;

/**
 * Turns a query into its shape, so slow runs of one statement group
 * together and no value ever leaves the process. Laravel already reports
 * bound values as `?`; anything written straight into the SQL (a quoted
 * name, a date, an id) is replaced here too.
 */
final class SqlNormalizer
{
    public const MAX_LENGTH = 300;

    private const PATTERNS = [
        // 'quoted' strings, with '' or \' escapes inside (names, dates, JSON)
        "/'(?:[^'\\\\]|\\\\.|'')*'/s" => '?',
        // hex and binary literals
        '/\b0x[0-9a-f]+\b/i' => '?',
        "/\\bx'[0-9a-f]*'/i" => '?',
        // numbers that are not part of an identifier (t1, users_2fa stay)
        '/(?<![\w$.`])\d+(?:\.\d+)?(?:e[+-]?\d+)?(?![\w`])/i' => '?',
        // IN (?, ?, ?) of any length is one statement
        '/\(\s*\?(?:\s*,\s*\?)*\s*\)/' => '(?)',
        // multi-row VALUES lists
        '/(\(\?\))(?:\s*,\s*\(\?\))+/' => '$1',
        '/\s+/' => ' ',
    ];

    /** In MySQL a "double quoted" token is a string; elsewhere it names a table or column. */
    private const MYSQL_DOUBLE_QUOTED = '/"(?:[^"\\\\]|\\\\.|"")*"/s';

    public static function normalize(string $sql, ?string $driver = null): string
    {
        if ($driver === 'mysql' || $driver === 'mariadb') {
            $sql = (string) preg_replace(self::MYSQL_DOUBLE_QUOTED, '?', $sql);
        }

        $normalized = preg_replace(array_keys(self::PATTERNS), array_values(self::PATTERNS), $sql);

        if (! is_string($normalized)) {
            return '(unreadable statement)';
        }

        $normalized = trim($normalized);

        return mb_strlen($normalized) > self::MAX_LENGTH
            ? mb_substr($normalized, 0, self::MAX_LENGTH)
            : $normalized;
    }
}
