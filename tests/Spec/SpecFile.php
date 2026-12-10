<?php

declare(strict_types=1);

namespace Tasalio\Tests\Spec;

/**
 * Reads the vendored contract in `spec/`. It is copied from the server's published spec and must
 * never be edited here: the tests exist to fail when the SDK and that copy disagree.
 */
final class SpecFile
{
    /**
     * @return array<string, mixed>
     */
    public static function load(string $name): array
    {
        $dir = __DIR__.'/../../spec/';
        $text = @file_get_contents(is_file($dir.$name) ? $dir.$name : $dir.'contracts/'.$name);
        if ($text === false) {
            throw new \RuntimeException("spec file missing: {$name}");
        }
        $data = json_decode($text, true, 512, \JSON_THROW_ON_ERROR);
        if (!\is_array($data)) {
            throw new \RuntimeException("spec file is not an object: {$name}");
        }

        /** @var array<string, mixed> $data */
        return $data;
    }

    /**
     * The capabilities `tasalio-spec.json` declares. A case tagged with another one is not this SDK's to run.
     *
     * @return list<string>
     */
    public static function capabilities(): array
    {
        $declared = self::manifest()['capabilities'] ?? null;

        return \is_array($declared) ? array_values(array_filter($declared, is_string(...))) : [];
    }

    /**
     * @return array<mixed>
     */
    private static function manifest(): array
    {
        $manifest = json_decode((string) file_get_contents(__DIR__.'/../../tasalio-spec.json'), true, 16, \JSON_THROW_ON_ERROR);

        return \is_array($manifest) ? $manifest : [];
    }

    /**
     * The fixture's cases this SDK's capabilities cover and `tasalio-spec.json` does not skip, keyed by name so PHPUnit reports each one by what it checks.
     *
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function cases(string $name, string $key = 'cases'): array
    {
        $out = [];
        $capabilities = self::capabilities();
        $skipped = self::manifest()['skipped'] ?? [];
        $cases = self::load($name)[$key] ?? [];
        if (!\is_array($cases)) {
            return $out;
        }
        foreach ($cases as $i => $case) {
            if (!\is_array($case)) {
                continue;
            }
            if (isset($case['capability']) && !\in_array($case['capability'], $capabilities, true)) {
                continue;
            }
            /** @var array<string, mixed> $case */
            $label = \is_string($case['name'] ?? null) ? $case['name'] : (string) $i;
            if (\is_array($skipped) && isset($skipped[$label])) {
                continue;
            }
            $out[$label] = [$case];
        }

        return $out;
    }
}
