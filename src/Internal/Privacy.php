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
    /** `spec/contracts/bot-user-agents.json`: a User-Agent holding one, in any case, gets no request span and no trace. */
    public const BOT_USER_AGENTS = [
        'Googlebot', 'Bingbot', 'AhrefsBot', 'SemrushBot', 'YandexBot', 'DuckDuckBot', 'Baiduspider', 'facebookexternalhit', 'Twitterbot',
        'Applebot', 'PetalBot', 'HeadlessChrome', 'PhantomJS', 'Lighthouse', 'Tasalio-Uptime',
    ];

    private const HEADERS = ['accept', 'accept-language', 'content-length', 'content-type', 'host', 'referer', 'user-agent'];
    private const SENSITIVE_HEADER = '/auth|token|secret|password|passwd|pwd|key|jwt|bearer|sso|saml|csrf|xsrf|credential|session|sid|identity|signature|cookie/';
    /** Headers that carry the visitor's address, which only `sendDefaultPii` sends. */
    private const IP_HEADER = '/forwarded|(?:^|-)ip(?:v6)?(?:-|$)|external-address/';
    private const MAX_HEADER_VALUE_BYTES = 1024;

    /**
     * @param array<array-key, mixed> $headers
     * @param list<string>            $requestHeaders names sent besides the seven
     *
     * @return array<string, string>
     */
    public static function headers(array $headers, bool $sendDefaultPii, Normalizer $normalizer, array $requestHeaders = []): array
    {
        $out = [];
        foreach ($headers as $name => $value) {
            $name = strtolower((string) $name);
            $value = Input::header($value);
            if ($value === null) {
                continue;
            }
            if (!$sendDefaultPii && (preg_match(self::IP_HEADER, $name) === 1 || !(\in_array($name, self::HEADERS, true) || \in_array($name, $requestHeaders, true)))) {
                continue;
            }
            $out[$name] = match (true) {
                $name === 'referer' => $normalizer->string(self::url($value), self::MAX_HEADER_VALUE_BYTES),
                preg_match(self::SENSITIVE_HEADER, $name) === 1, $normalizer->isSensitiveKey($name) => Redactor::MASK,
                default => $normalizer->string($value, self::MAX_HEADER_VALUE_BYTES),
            };
        }

        return $out;
    }

    public static function isBot(string $userAgent): bool
    {
        foreach (self::BOT_USER_AGENTS as $bot) {
            if (stripos($userAgent, $bot) !== false) {
                return true;
            }
        }

        return false;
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
