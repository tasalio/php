<?php

declare(strict_types=1);

namespace Tasalio\Internal;

/**
 * Byte-accurate string handling.
 *
 * The server counts bytes and refuses an oversize value outright rather than truncating it, so
 * every cap is applied here in bytes, and a cut never lands inside a UTF-8 sequence: half a
 * character is invalid UTF-8, and invalid UTF-8 cannot be JSON-encoded at all.
 *
 * @internal
 */
final class Bytes
{
    public static function truncate(string $value, int $maxBytes): string
    {
        if ($maxBytes <= 0) {
            return '';
        }
        if (\strlen($value) <= $maxBytes) {
            return $value;
        }
        $cut = $maxBytes;
        // The byte at $cut is the first one left out. While it continues a sequence, the character
        // it belongs to started earlier and would be split, so the cut moves back to its first byte.
        // A character has three continuation bytes at most; more than that is not UTF-8 to keep whole.
        for ($back = 0; $back < 3 && $cut > 0 && (\ord($value[$cut]) & 0xC0) === 0x80; ++$back) {
            --$cut;
        }

        return substr($value, 0, $cut);
    }

    /** The last $maxBytes bytes at most, starting on a character. */
    public static function tail(string $value, int $maxBytes): string
    {
        $from = \strlen($value) - $maxBytes;
        if ($from <= 0) {
            return $value;
        }
        for ($forward = 0; $forward < 3 && isset($value[$from]) && (\ord($value[$from]) & 0xC0) === 0x80; ++$forward) {
            ++$from;
        }

        return substr($value, $from);
    }

    /** Valid UTF-8: a byte that is not becomes U+FFFD, as the JSON encoder would write it. */
    public static function utf8(string $value): string
    {
        if (preg_match('//u', $value) === 1) {
            return $value;
        }
        $clean = json_decode((string) json_encode($value, \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_UNESCAPED_UNICODE), false, 2);

        return \is_string($clean) ? $clean : '';
    }
}
