<?php

declare(strict_types=1);

namespace Tasalio\Internal;

/**
 * What never leaves the app (spec section 19): values under a sensitive key, the literal strings of
 * `redactValues`, and whatever matches the value patterns the server runs too.
 *
 * The keys and patterns are `spec/contracts/redacted-keys.json` and `redact-patterns.json`, asserted
 * against them by a test. A pattern runs only on a string that holds what it needs to match, so a
 * plain value costs a few substring checks.
 *
 * @internal
 */
final class Redactor
{
    public const MASK = '[Filtered]';
    public const MIN_BYTES = 8;

    /** A string is redacted this far past its limit, so a secret that straddles the limit is matched whole. */
    public const SLACK_BYTES = 1024;

    public const KEYS = [
        'password', 'passwd', 'pwd', 'passphrase', 'secret', 'token', 'auth', 'authorization', 'api key', 'apikey', 'private key', 'jwt',
        'bearer', 'session', 'session id', 'sessionid', 'sid', 'cookie', 'set cookie', 'csrf', 'xsrf', 'credential', 'credentials',
        'signature', 'dsn', 'connection string', 'card number', 'cvv', 'cvc', 'pin', 'otp', 'ssn', 'iban',
    ];

    /** In the contract's order, which is observable where two patterns cover the same bytes: name => [pattern, replacement, check]. */
    public const PATTERNS = [
        'pem_private_key' => ['%-----BEGIN[A-Z ]*PRIVATE KEY-----(?:[\s\S]*?-----END[A-Z ]*PRIVATE KEY-----|[\s\S]*$)%D', '[Filtered]', null],
        'url_userinfo' => ['%([A-Za-z][A-Za-z0-9+.-]*://)[^/\s:@]*:[^/\s?#]*@%D', '$1[Filtered]@', null],
        'query_secret' => ['%([?&#;][^=&#\s]*(?:token|passw|pwd|secret|api[_-]?key|access[_-]?key|signature|credential|auth)[^=&#\s]*=|[?&#;](?:sig|key|code)=)[^&#\s"\'<>]+%iD', '$1[Filtered]', null],
        'assigned_secret' => ['%([A-Za-z0-9_.-]*(?:password|passwd|passphrase|secret|api[_-]?key|token|private[_-]?key|credential)[A-Za-z0-9_.-]*["\']?[ \t]*[:=][ \t]*["\']?)([^\s"\',;&{}\[][^\s"\',;&{}]{3,})%iD', '$1[Filtered]', null],
        'jwt' => ['%\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{2,}(?:\.[A-Za-z0-9_-]*)?%D', '[Filtered]', null],
        'vendor_key' => ['%\b(?:[sr]k_(?:live|test)_[A-Za-z0-9]{10,}|[a-z]{3}_sk_[A-Za-z0-9]{10,}|sk-(?:ant-|proj-)?[A-Za-z0-9_-]{20,}|(?:AKIA|ASIA)[0-9A-Z]{16}|AIza[0-9A-Za-z_-]{35}|gh[pousr]_[A-Za-z0-9]{36,}|github_pat_[A-Za-z0-9_]{22,}|glpat-[A-Za-z0-9_-]{20,}|xox[abeoprs]-[A-Za-z0-9-]{10,}|shp(?:at|ca|pa|ss)_[a-fA-F0-9]{32}|npm_[A-Za-z0-9]{36}|SG\.[A-Za-z0-9_-]{22}\.[A-Za-z0-9_-]{43})%D', '[Filtered]', null],
        'auth_scheme' => ['%\b(Bearer|Basic)[ \t]+([A-Za-z0-9._~+/=-]{12,})%iD', '$1 [Filtered]', 'credential'],
        'card' => ['%\b[2-6](?:[ -]?[0-9]){12,18}\b%D', '[Filtered]', 'luhn'],
        'iban' => ['%\b[A-Z]{2}[0-9]{2}(?:[ ]?[A-Z0-9]){11,30}\b%D', '[Filtered]', 'iban_mod97'],
    ];

    private const MIN_LITERAL_BYTES = 8;
    private const MIN_ENV_VALUE_BYTES = 12;
    private const KEY_CACHE = 2000;

    /** @var list<string> each entry's words as ` a run ` */
    private array $runs = [];
    /** @var list<string> entries written `/…/flags` */
    private array $keyPatterns = [];
    /** @var list<string> */
    private array $literals = [];
    /** @var array<string, bool> */
    private array $keys = [];

    /**
     * @param list<string> $redactedKeys words, or a pattern written `/…/flags`
     * @param list<string> $redactValues literal strings
     */
    public function __construct(array $redactedKeys = [], array $redactValues = [])
    {
        $this->addKeys([...self::KEYS, ...$redactedKeys]);
        foreach ($redactValues as $literal) {
            if (\strlen($literal) >= self::MIN_LITERAL_BYTES) {
                $this->literals[] = $literal;
            }
        }
        // The longest first, so a value that holds another is replaced whole.
        usort($this->literals, static fn (string $a, string $b): int => \strlen($b) <=> \strlen($a));
    }

    /**
     * @param list<string> $entries words, or a pattern written `/…/flags`
     */
    public function addKeys(array $entries): void
    {
        foreach ($entries as $entry) {
            if (self::isPattern($entry)) {
                $this->keyPatterns[] = $entry;
                continue;
            }
            $run = implode(' ', self::words($entry));
            if ($run !== '') {
                $this->runs[] = ' '.$run.' ';
            }
        }
        $this->keys = [];
    }

    /** Whether an entry of `redactedKeys` is a usable pattern rather than words. */
    public static function isPattern(string $entry): bool
    {
        return \strlen($entry) > 2 && $entry[0] === '/' && preg_match('/^\/.*\/[a-zA-Z]*$/s', $entry) === 1 && @preg_match($entry, '') !== false;
    }

    /**
     * The values of the environment variables whose names say they are secrets (`DB_PASSWORD`,
     * `PAYMENT_WEBHOOK_SECRET`): the only way to catch a secret with no recognisable shape.
     *
     * @param array<array-key, mixed> $environment
     *
     * @return list<string>
     */
    public function secretsOf(array $environment): array
    {
        $out = [];
        // The shell's working directory is named like a password and is in every stack frame's path.
        unset($environment['PWD'], $environment['OLDPWD']);
        foreach ($environment as $name => $value) {
            if (\is_string($value) && \strlen($value) >= self::MIN_ENV_VALUE_BYTES && !ctype_digit($value) && $this->isSensitiveKey((string) $name)) {
                $out[] = $value;
            }
        }

        return $out;
    }

    public function isSensitiveKey(string $key): bool
    {
        $known = $this->keys[$key] ?? null;
        if ($known !== null) {
            return $known;
        }
        if (\count($this->keys) >= self::KEY_CACHE) {
            $this->keys = [];
        }

        return $this->keys[$key] = $this->matches($key);
    }

    /** Redacted with room past $maxBytes, then cut to it: valid UTF-8, never half a character. */
    public function text(string $value, int $maxBytes): string
    {
        return Bytes::truncate($this->wide($value, $maxBytes), $maxBytes);
    }

    /** text() before its cut, for a caller that reports what the cut removes. */
    public function wide(string $value, int $maxBytes): string
    {
        if (\strlen($value) < self::MIN_BYTES && ($value === '' || preg_match('//u', $value) === 1)) {
            return $value;
        }

        return $this->value(Bytes::utf8(Bytes::truncate($value, $maxBytes + self::SLACK_BYTES)));
    }

    /** The literals, then every pattern in order. */
    public function value(string $text): string
    {
        if ($this->literals !== []) {
            $text = str_replace($this->literals, self::MASK, $text);
        }
        if (\strlen($text) < self::MIN_BYTES) {
            return $text;
        }
        $digits = strpbrk($text, '0123456789') !== false;
        $assigned = strpbrk($text, ':=') !== false;
        foreach (self::PATTERNS as $name => [$pattern, $replacement, $check]) {
            $worth = match ($name) {
                'pem_private_key' => str_contains($text, '-----BEGIN'),
                'url_userinfo' => str_contains($text, '://') && str_contains($text, '@'),
                'query_secret' => str_contains($text, '='),
                'assigned_secret' => $assigned,
                'jwt' => str_contains($text, 'eyJ'),
                'vendor_key' => strpbrk($text, '_-.') !== false || str_contains($text, 'AKIA') || str_contains($text, 'ASIA') || str_contains($text, 'AIza'),
                'auth_scheme' => stripos($text, 'bearer') !== false || stripos($text, 'basic') !== false,
                default => $digits,
            };
            if (!$worth) {
                continue;
            }
            $text = ($check === null
                ? preg_replace($pattern, $replacement, $text)
                : preg_replace_callback($pattern, static fn (array $m): string => self::passes($check, $m, $text) ? str_replace('$1', $m[1][0] ?? '', $replacement) : $m[0][0], $text, -1, $count, \PREG_OFFSET_CAPTURE)) ?? $text;
        }

        return $text;
    }

    /**
     * @param array<int, array{string, int}> $match
     */
    private static function passes(string $check, array $match, string $text): bool
    {
        [$found, $at] = $match[0];
        if ($check === 'credential') {
            $token = $match[2][0] ?? '';

            return strpbrk($token, '0123456789._~+/=-') !== false || (preg_match('/^.+[A-Z]/', $token) === 1 && preg_match('/[a-z]/', $token) === 1);
        }
        if ($check === 'luhn') {
            $end = $at + \strlen($found);
            // Part of a decimal number: 0.4242424242424242 is not a card.
            if (($at >= 2 && $text[$at - 1] === '.' && ctype_digit($text[$at - 2])) || (isset($text[$end + 1]) && $text[$end] === '.' && ctype_digit($text[$end + 1]))) {
                return false;
            }
            $digits = preg_replace('/\D/', '', $found) ?? '';
            $sum = 0;
            for ($i = \strlen($digits) - 1, $double = false; $i >= 0; --$i, $double = !$double) {
                $digit = (int) $digits[$i];
                $sum += $double ? ($digit < 5 ? $digit * 2 : $digit * 2 - 9) : $digit;
            }

            return \strlen($digits) >= 13 && \strlen($digits) <= 19 && $sum % 10 === 0;
        }
        $iban = str_replace(' ', '', $found);
        if (\strlen($iban) < 15 || \strlen($iban) > 34) {
            return false;
        }
        $remainder = 0;
        foreach (str_split(substr($iban, 4).substr($iban, 0, 4)) as $char) {
            $remainder = ctype_digit($char) ? ($remainder * 10 + (int) $char) % 97 : ($remainder * 100 + \ord($char) - 55) % 97;
        }

        return $remainder === 1;
    }

    private function matches(string $key): bool
    {
        $words = ' '.implode(' ', self::words($key)).' ';
        foreach ($this->runs as $run) {
            if (str_contains($words, $run)) {
                return true;
            }
        }
        foreach ($this->keyPatterns as $pattern) {
            if (@preg_match($pattern, $key) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * `userToken`, `user_token`, `X-User-Token` and `AWSSecretKey` split into lowercase words.
     *
     * @return list<string>
     */
    private static function words(string $key): array
    {
        $split = preg_replace('/(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', ' ', $key) ?? $key;

        return array_values(array_filter(preg_split('/[\s_.\-]+/', strtolower($split)) ?: [], static fn (string $w): bool => $w !== ''));
    }
}
