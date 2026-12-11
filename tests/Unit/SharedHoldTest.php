<?php

declare(strict_types=1);

namespace Tasalio\Tests\Unit;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\RequiresSetting;
use PHPUnit\Framework\TestCase;
use Tasalio\Internal\Dispatcher;
use Tasalio\Internal\Logger;
use Tasalio\Internal\Options;
use Tasalio\Internal\SharedHold;
use Tasalio\Tests\Support\RecordingTransport;

/**
 * A PHP request lives for milliseconds, so what one learns about the ingest host has to reach the
 * next: each dispatcher here stands for one request of the same pool.
 */
final class SharedHoldTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().\DIRECTORY_SEPARATOR.'tasalio-hold-test-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->directory.\DIRECTORY_SEPARATOR.'*') ?: []);
        rmdir($this->directory);
    }

    public function testARateLimitOneRequestWasGivenHoldsTheNextAndNoOtherProject(): void
    {
        $limited = new RecordingTransport();
        $limited->respond(429, ['message' => 'rate_limited'], ['retry-after' => '60']);
        self::assertFalse($this->flushOne($limited, 'tsl_sk_one'));
        self::assertCount(1, $limited->requests);

        $next = new RecordingTransport();
        self::assertFalse($this->flushOne($next, 'tsl_sk_one'));
        self::assertSame([], $next->requests, 'the next request sent into a hold the one before it was given');

        $other = new RecordingTransport();
        self::assertTrue($this->flushOne($other, 'tsl_sk_two'));
        self::assertCount(1, $other->requests);
    }

    public function testAnOutageOneRequestMetHoldsTheNextUntilARequestGetsThrough(): void
    {
        $down = new RecordingTransport();
        $down->fail(new \RuntimeException('the connection was refused'));
        self::assertFalse($this->flushOne($down, 'tsl_sk_one'));

        $next = new RecordingTransport();
        self::assertFalse($this->flushOne($next, 'tsl_sk_one'));
        self::assertSame([], $next->requests);

        $hold = new SharedHold('https://in.example', 'tsl_sk_one', $this->directory);
        [$seconds, $strikes] = $hold->read()['event'] ?? [0.0, 0];
        self::assertGreaterThan(0, $seconds);
        self::assertLessThanOrEqual(60, $seconds);
        self::assertSame(1, $strikes);

        // A network failure says nothing of one category: the host is down for them all.
        $hold->clear(array_keys($hold->read()));
        self::assertSame([], $hold->read());
        $up = new RecordingTransport();
        self::assertTrue($this->flushOne($up, 'tsl_sk_one'));
        self::assertCount(1, $up->requests);
    }

    public function testAServerErrorWithoutRetryAfterHoldsTheNextRequest(): void
    {
        $failing = new RecordingTransport();
        $failing->respond(500, ['message' => 'internal_error']);
        self::assertFalse($this->flushOne($failing, 'tsl_sk_one'));

        $next = new RecordingTransport();
        self::assertFalse($this->flushOne($next, 'tsl_sk_one'));
        self::assertSame([], $next->requests);
    }

    public function testAStoreThatCannotBeReadIsNoHoldAndAHoldEnds(): void
    {
        $hold = new SharedHold('https://in.example', 'tsl_sk_one', $this->directory);
        $hold->write(['event' => [0.05, 2, 0.0]]);
        $file = (glob($this->directory.\DIRECTORY_SEPARATOR.'*') ?: [])[0] ?? '';
        self::assertStringNotContainsString('tsl_sk_one', $file.file_get_contents($file), 'the key is in the file or its name');
        self::assertSame(2, $hold->read()['event'][1] ?? null);
        usleep(60_000);
        self::assertSame([], $hold->read());

        file_put_contents($file, '{"event": "for ever", "log": [9e99');
        self::assertSame([], $hold->read());
        self::assertSame([], (new SharedHold('https://in.example', 'tsl_sk_one', $this->directory.\DIRECTORY_SEPARATOR.'gone'))->read());
        (new SharedHold('https://in.example', 'tsl_sk_one', $this->directory.\DIRECTORY_SEPARATOR.'gone'))->write(['event' => [60.0, 1, 0.0]]);
    }

    #[RequiresPhpExtension('apcu')]
    #[RequiresSetting('apc.enable_cli', '1')]
    public function testTheHoldIsKeptInApcuWhenItIsOn(): void
    {
        $key = 'tsl_sk_'.bin2hex(random_bytes(6));
        $files = glob(sys_get_temp_dir().\DIRECTORY_SEPARATOR.'tasalio-hold-*');
        $hold = new SharedHold('https://in.example', $key);
        $hold->write(['event' => [60.0, 3, 60.0]]);

        self::assertSame(3, (new SharedHold('https://in.example', $key))->read()['event'][1] ?? null);
        self::assertSame([], (new SharedHold('https://in.example', $key.'x'))->read());
        self::assertSame($files, glob(sys_get_temp_dir().\DIRECTORY_SEPARATOR.'tasalio-hold-*'), 'a file was written beside APCu');
        $hold->clear(['event']);
        self::assertSame([], (new SharedHold('https://in.example', $key))->read());
    }

    public function testAnExplicitFlushLiftsTheFloorOfAnUnavailableHostAndNeverAWaitTheServerSet(): void
    {
        $unavailable = new RecordingTransport();
        $unavailable->respond(503);
        self::assertFalse($this->flushOne($unavailable, 'tsl_sk_one'));
        $next = new RecordingTransport();
        self::assertFalse($this->flushOne($next, 'tsl_sk_one'));
        self::assertSame([], $next->requests, 'the next request sent inside the 10 s floor');
        $explicit = new RecordingTransport();
        self::assertTrue($this->flushOne($explicit, 'tsl_sk_one', lift: true));
        self::assertCount(1, $explicit->requests);

        $told = new RecordingTransport();
        $told->respond(503, null, ['retry-after' => '30']);
        self::assertFalse($this->flushOne($told, 'tsl_sk_one'));
        $explicit = new RecordingTransport();
        self::assertFalse($this->flushOne($explicit, 'tsl_sk_one', lift: true));
        self::assertSame([], $explicit->requests, 'an explicit flush sent inside the wait the server asked for');
    }

    /** One request's worth: a dispatcher that queues an event and flushes, explicitly when $lift. */
    private function flushOne(RecordingTransport $transport, string $key, bool $lift = false): bool
    {
        $logger = new Logger(static function (): void {});
        $options = Options::resolve(['key' => $key, 'host' => 'https://in.example', 'transport' => $transport, 'gzip' => false], $logger);
        $dispatcher = new Dispatcher($options, $logger, 10, shared: new SharedHold($options->host, $options->key, $this->directory));
        $dispatcher->events->push('event', ['event' => 'seen']);

        return $dispatcher->flush(lift: $lift);
    }
}
