<?php

declare(strict_types=1);

namespace Tasalio\Tests\Support;

/** Reading what was sent, without a check per level. */
final class Wire
{
    /**
     * `Wire::get($error, 'exceptions', 0, 'value')`, or null where the path is missing.
     */
    public static function get(mixed $value, string|int ...$path): mixed
    {
        foreach ($path as $key) {
            if (!\is_array($value) || !\array_key_exists($key, $value)) {
                return null;
            }
            $value = $value[$key];
        }

        return $value;
    }

    /** A string attribute of an OTLP span or log record. */
    public static function attribute(mixed $record, string $key): ?string
    {
        $attributes = self::get($record, 'attributes');
        foreach (\is_array($attributes) ? $attributes : [] as $attribute) {
            if (self::get($attribute, 'key') === $key) {
                $value = self::get($attribute, 'value', 'stringValue');

                return \is_string($value) ? $value : null;
            }
        }

        return null;
    }

    /**
     * The lines a console command wrote, which end as the platform ends them.
     *
     * @return list<string>
     */
    public static function lines(string $output): array
    {
        return preg_split('/\R/', trim($output)) ?: [];
    }
}
