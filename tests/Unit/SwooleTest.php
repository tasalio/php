<?php

declare(strict_types=1);

namespace Tasalio\Tests\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tasalio\Client;
use Tasalio\Tests\Support\RecordingTransport;

/** Needs the swoole extension, so it runs only in the CI job that installs it: `phpunit --group swoole`. */
#[Group('swoole')]
final class SwooleTest extends TestCase
{
    public function testCoroutinesServingRequestsAtOnceEachKeepTheirOwnScope(): void
    {
        $client = new Client(['key' => 'tsl_sk_unit', 'transport' => new RecordingTransport(), 'autoFlush' => false, 'logger' => static function (): void {}]);
        $seen = [];

        \Swoole\Coroutine\run(static function () use ($client, &$seen): void {
            foreach (['a', 'b'] as $user) {
                \Swoole\Coroutine::create(static function () use ($client, &$seen, $user): void {
                    $client->enterScope()->setUserId($user);
                    \Swoole\Coroutine::sleep(0.01);
                    $seen[$user] = $client->scope()->userId();
                });
            }
        });

        self::assertSame(['a' => 'a', 'b' => 'b'], $seen);
        self::assertNull($client->scope()->userId());
    }
}
