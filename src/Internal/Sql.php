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

    /** Where `"…"` is a string and not an identifier, and `\` escapes in a string. */
    private const MYSQL = ['mysql', 'mariadb'];

    /**
     * Every literal as `?`: `'…'` with its `E`, `X`, `N` or `B` prefix, `$tag$…$tag$`, `0x…`, numbers,
     * and `"…"` on the databases that read it as a string. Comments and quoted identifiers are kept
     * as they are, and read first, so a quote inside one pairs with nothing. A literal the cut left
     * open is masked to the end.
     */
    public static function mask(string $sql, string $system = ''): string
    {
        $mysql = \in_array($system, self::MYSQL, true);
        $keep = $mysql ? '--[^\n]*|#[^\n]*|\/\*.*?(?:\*\/|$)|`[^`]*`?' : '--[^\n]*|\/\*.*?(?:\*\/|$)|"(?:[^"]|"")*"?';
        $strings = $mysql
            ? "(?<!\\w)[XxNnBb]?'(?:[^'\\\\]|\\\\.|'')*(?:'|$)|\"(?:[^\"\\\\]|\\\\.|\"\")*(?:\"|$)"
            : "(?<!\\w)[Ee]'(?:[^'\\\\]|\\\\.|'')*(?:'|$)|(?<!\\w)[XxNnBb]?'(?:[^']|'')*(?:'|$)|\\$((?:[A-Za-z_]\\w*)?)\\$.*?(?:\\$\\2\\$|$)";
        $pattern = '/('.$keep.')|'.$strings.'|\b0[xX][0-9A-Fa-f]+\b|(?<![\w$.])-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?\b/sD';
        $masked = preg_replace_callback($pattern, static fn (array $m): string => $m[1] !== null ? $m[0] : '?', Bytes::truncate($sql, self::MAX_BYTES), -1, $count, \PREG_UNMATCHED_AS_NULL);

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
