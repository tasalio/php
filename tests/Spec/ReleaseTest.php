<?php

declare(strict_types=1);

namespace Tasalio\Tests\Spec;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tasalio\Internal\Logger;
use Tasalio\Internal\Options;

/** Every case of `spec/fixtures/release.json`: the release an SDK finds in a given environment. */
final class ReleaseTest extends TestCase
{
    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function cases(): array
    {
        return SpecFile::cases('fixtures/release.json');
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('cases')]
    public function testFindsTheRelease(array $case): void
    {
        $env = \is_array($case['env'] ?? null) ? $case['env'] : [];
        $options = ['key' => 'tsl_sk_test'];
        foreach (\is_array($case['options'] ?? null) ? $case['options'] : [] as $name => $value) {
            $options[(string) $name] = $value;
        }
        $resolved = Options::resolve(
            $options,
            new Logger(static function (): void {}),
            static fn (string $name): string|false => \is_string($env[$name] ?? null) ? $env[$name] : false,
            $env,
        );

        self::assertSame($case['release'] ?? '', $resolved->release);
    }
}
