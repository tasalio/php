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
     * `headers->all()` or `$_SERVER` (`HTTP_*`).
     *
     * @return array<string, string>
     */
    public static function headers(mixed $request): array
    {
        if (\is_object($request) && method_exists($request, 'getHeaders')) {
            $request = $request->getHeaders();
        }
        $out = [];
        foreach (Input::map($request) ?? [] as $name => $value) {
            $key = strtolower(str_replace('_', '-', $name));
            if (str_starts_with($key, 'http-')) {
                $key = substr($key, 5);
            }
            $value = Input::header($value);
            if ($value !== null) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /**
     * @return array{trace: string, span: string, sampled: bool}|null
     */
    public static function traceparent(?string $header): ?array
    {
        if ($header === null || preg_match('/^[0-9a-f]{2}-((?!0{32})[0-9a-f]{32})-((?!0{16})[0-9a-f]{16})-([0-9a-f]{2})/', strtolower(trim($header)), $m) !== 1) {
            return null;
        }

        return ['trace' => $m[1], 'span' => $m[2], 'sampled' => (hexdec($m[3]) & 1) === 1];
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
                $out[trim($pair[0])] = urldecode(trim($pair[1]));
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
