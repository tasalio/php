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
    public static function mask(string $sql): string
    {
        $masked = preg_replace(["/'(?:[^'\\\\]|\\\\.|'')*'/s", '/(?<![\w$.])-?\d+(?:\.\d+)?\b/'], '?', Bytes::truncate($sql, 4096));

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

        return ['db.system.name' => $system, 'db.query.text' => self::mask($sql), 'db.operation.name' => self::operation($sql)];
    }
}
