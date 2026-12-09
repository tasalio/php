<?php

declare(strict_types=1);

namespace Tasalio\Internal;

/**
 * What leaves about a request and a URL (spec section 19): the request headers, and paths and URLs
 * with their ids, tokens, userinfo, query and fragment taken out.
 *
 * @internal
 */
final class Privacy
{
    private const HEADERS = ['accept', 'accept-language', 'content-length', 'content-type', 'host', 'referer', 'user-agent'];
    private const SENSITIVE_HEADER = '/auth|token|secret|password|passwd|pwd|key|jwt|bearer|sso|saml|csrf|xsrf|credential|session|sid|identity|signature|cookie/';

    /**
     * @param array<array-key, mixed> $headers
     * @param list<string>            $redactedKeys
     *
     * @return array<string, string>
     */
    public static function headers(array $headers, bool $sendDefaultPii, array $redactedKeys): array
    {
        $out = [];
        foreach ($headers as $name => $value) {
            $name = strtolower((string) $name);
            $value = Input::header($value);
            if ($value === null || (!$sendDefaultPii && !\in_array($name, self::HEADERS, true))) {
                continue;
            }
            $out[$name] = match (true) {
                $name === 'referer' => self::url($value),
                preg_match(self::SENSITIVE_HEADER, $name) === 1, Normalizer::isSensitiveKey($name, $redactedKeys) => Scrub::FILTERED,
                default => $value,
            };
        }

        return $out;
    }

    public static function path(string $path): string
    {
        return implode('/', array_map(static function (string $segment): string {
            $text = rawurldecode($segment);
            $id = preg_match('/^\d+$/', $text) === 1 || str_contains($text, '@') || (preg_match('/^.{16}/su', $text) !== 0 && preg_match('/\d|^[\da-f-]+$/i', $text) === 1);

            return $id ? '*' : $segment;
        }, explode('/', explode('#', explode('?', $path, 2)[0], 2)[0])));
    }

    public static function url(string $url): string
    {
        preg_match('~^(?:[a-z][a-z\d+.-]*:)?(?://[^/?#]*)?~i', $url, $m);
        $origin = $m[0] ?? '';

        return (preg_replace('~^([^/]*//)[^/?#]*@~', '$1', $origin) ?? $origin).self::path(substr($url, \strlen($origin)));
    }
}
