<?php

declare(strict_types=1);

namespace Tasalio\Internal;

/**
 * What a database span says about its query (spec: `db.query.text` with literals masked).
 *
 * @internal
 */
final class Sql
{
    /** The statement is cut to this before it is masked, so a megabyte of SQL costs what 16 KiB does. */
    private const MAX_BYTES = 16_384;

    /** Where `"…"` is a string and not an identifier. */
    private const DOUBLE_QUOTED_STRINGS = ['mysql', 'mariadb'];

    /**
     * Every literal as `?`: `'…'` with its `E`, `X`, `N` or `B` prefix, `$tag$…$tag$`, `0x…`, numbers,
     * and `"…"` on the databases that read it as a string. A literal the cut left open is masked to the end.
     */
    public static function mask(string $sql, string $system = ''): string
    {
        $patterns = [
            '/\$((?:[A-Za-z_]\w*)?)\$.*?(?:\$\1\$|$)/sD',
            "/(?:(?<!\w)[EeXxNnBb])?'(?:[^'\\\\]|\\\\.|'')*(?:'|$)/sD",
            '/\b0[xX][0-9A-Fa-f]+\b/',
            '/(?<![\w$.])-?\d+(?:\.\d+)?\b/',
        ];
        if (\in_array($system, self::DOUBLE_QUOTED_STRINGS, true)) {
            array_splice($patterns, 2, 0, ['/"(?:[^"\\\\]|\\\\.|"")*(?:"|$)/sD']);
        }
        $masked = preg_replace($patterns, '?', Bytes::truncate($sql, self::MAX_BYTES));

        return \is_string($masked) ? $masked : '';
    }

    public static function operation(string $sql): string
    {
        return preg_match('/^\s*(\w+)/', $sql, $m) === 1 ? strtoupper($m[1]) : 'QUERY';
    }

    /**
     * The attributes of a query's span.
     *
     * @return array<string, string>
     */
    public static function attributes(string $system, string $sql): array
    {
        $system = ['pgsql' => 'postgresql', 'postgres' => 'postgresql', 'sqlsrv' => 'microsoft.sql_server', 'oci' => 'oracle.db'][strtolower($system)] ?? strtolower($system);

        return ['db.system.name' => $system, 'db.query.text' => self::mask($sql, $system), 'db.operation.name' => self::operation($sql)];
    }
}
