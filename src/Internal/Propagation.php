<?php

declare(strict_types=1);

namespace Tasalio\Internal;

/**
 * The browser's identity and the trace, as they arrive on a request and leave on one (spec 4.4):
 * `traceparent`, `baggage` with `tasalio.device_id` and `tasalio.session_id`, and the `tsl_did`
 * and `tsl_ses` cookies a full page load carries instead.
 *
 * @internal
 */
final class Propagation
{
    /**
     * Header names lower-cased, from `getallheaders()`, a PSR-7 `getHeaders()` array, Symfony's
     * `headers->all()` or `$_SERVER` (`HTTP_*`), or `Name: value` lines. A repeated `baggage` or
     * `cookie` is joined; any other header keeps its first value.
     *
     * @return array<string, string>
     */
    public static function headers(mixed $request): array
    {
        if (\is_object($request) && method_exists($request, 'getHeaders')) {
            $request = $request->getHeaders();
        }
        $out = [];
        foreach (\is_array($request) ? $request : [] as $name => $values) {
            if (\is_int($name)) {
                if (!\is_string($values) || !str_contains($values, ':')) {
                    continue;
                }
                [$name, $values] = explode(':', $values, 2);
                $values = ltrim($values);
            }
            $key = strtolower(str_replace('_', '-', $name));
            if (str_starts_with($key, 'http-')) {
                $key = substr($key, 5);
            }
            foreach (\is_array($values) ? $values : [$values] as $value) {
                if (!\is_string($value)) {
                    continue;
                }
                $join = match ($key) {
                    'baggage' => ',',
                    'cookie' => '; ',
                    default => null,
                };
                if (!isset($out[$key])) {
                    $out[$key] = $value;
                } elseif ($join !== null) {
                    $out[$key] .= $join.$value;
                }
            }
        }

        return $out;
    }

    /**
     * @return array{trace: string, span: string, sampled: bool}|null
     */
    public static function traceparent(?string $header): ?array
    {
        // Version ff is invalid; version 00 has nothing after the flags, a later one may.
        if ($header === null || preg_match('/^(?!ff)([0-9a-f]{2})-((?!0{32})[0-9a-f]{32})-((?!0{16})[0-9a-f]{16})-([0-9a-f]{2})(-.*)?$/s', strtolower(trim($header)), $m) !== 1 || ($m[1] === '00' && isset($m[5]))) {
            return null;
        }

        return ['trace' => $m[2], 'span' => $m[3], 'sampled' => (hexdec($m[4]) & 1) === 1];
    }

    /**
     * @return array<string, string>
     */
    public static function baggage(?string $header): array
    {
        $out = [];
        foreach (explode(',', Bytes::truncate($header ?? '', 8192)) as $member) {
            $pair = explode('=', explode(';', $member, 2)[0], 2);
            if (\count($pair) === 2) {
                $out[trim($pair[0])] = rawurldecode(trim($pair[1]));
            }
        }

        return $out;
    }

    /**
     * @return array<string, string>
     */
    public static function cookies(?string $header): array
    {
        $out = [];
        foreach (explode(';', Bytes::truncate($header ?? '', 8192)) as $cookie) {
            $pair = explode('=', $cookie, 2);
            if (\count($pair) === 2) {
                $out[trim($pair[0])] = urldecode(trim(trim($pair[1]), '"'));
            }
        }

        return $out;
    }

    /**
     * Whether an outgoing request may carry the trace and identity: its host is a target or below
     * one, or a target written `/like this/` matches the whole URL.
     *
     * @param list<string> $targets
     */
    public static function isTarget(string $url, array $targets): bool
    {
        $host = strtolower((string) parse_url($url, \PHP_URL_HOST));
        foreach ($targets as $target) {
            if (\strlen($target) > 2 && $target[0] === '/' && str_ends_with($target, '/')) {
                if (@preg_match($target, $url) === 1) {
                    return true;
                }
                continue;
            }
            $target = strtolower($target);
            if ($host !== '' && ($host === $target || str_ends_with($host, '.'.$target))) {
                return true;
            }
        }

        return false;
    }
}
