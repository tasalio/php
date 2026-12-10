<?php

declare(strict_types=1);

namespace Tasalio\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tasalio\Client;
use Tasalio\Tests\Support\IngestServer;
use Tasalio\Tests\Support\RawServer;

/**
 * Ingest down, slow, failing, refusing, hanging up or answering garbage: the app's own work answers
 * the same, as fast, and sending stays inside its bound. Against real sockets, with no warning
 * allowed (phpunit.xml fails on any).
 */
final class FaultsTest extends TestCase
{
    use IngestServer;

    use RawServer;

    /**
     * @return iterable<string, array{string}>
     */
    public static function faults(): iterable
    {
        foreach (['ok', 'down', 'slow', 'stall', 'error', 'ratelimit', 'toolarge', 'garbage', 'close', 'not-http'] as $fault) {
            yield $fault => [$fault];
        }
    }

    #[DataProvider('faults')]
    public function testTheAppIsUnchangedWhateverIngestDoes(string $fault): void
    {
        if ($fault === 'slow' || $fault === 'stall') {
            self::stallsTheServer();
        }
        $client = new Client(['key' => 'tsl_sk_fault', 'host' => $this->host($fault), 'autoFlush' => false, 'shutdownTimeoutMs' => 1000, 'requestTimeoutMs' => 800, 'logger' => static function (): void {}]);

        $started = microtime(true);
        self::assertSame('page', self::request($client));
        self::assertLessThan(0.2, microtime(true) - $started, 'a capture waited on the network');

        $started = microtime(true);
        $delivered = $client->flush();
        self::assertLessThan(1.6, microtime(true) - $started, 'flush() went past its bound');
        if (\in_array($fault, ['ok', 'garbage'], true)) {
            self::assertTrue($delivered);
        } else {
            self::assertFalse($delivered);
        }

        $started = microtime(true);
        $client->close();
        self::assertLessThan(1.6, microtime(true) - $started, 'close() went past its bound');
    }

    public function testACheckInNeverWaitsOnTheNetworkAndItsFlushIsBounded(): void
    {
        self::stallsTheServer();
        $client = new Client(['key' => 'tsl_sk_fault', 'host' => $this->host('slow'), 'autoFlush' => false, 'requestTimeoutMs' => 600, 'shutdownTimeoutMs' => 400, 'logger' => static function (): void {}]);
        $started = microtime(true);
        $client->checkIn('nightly', 'start');
        self::assertSame(7, $client->withHeartbeat('nightly', static fn (): int => 7));
        self::assertLessThan(0.1, microtime(true) - $started, 'a check-in waited on the network');

        $started = microtime(true);
        self::assertFalse($client->flush());
        self::assertLessThan(0.6, microtime(true) - $started, 'flush() went past its bound');
    }

    /** A request as a framework adapter runs it, with something of each kind captured. */
    private static function request(Client $client): string
    {
        $client->startRequest(['method' => 'GET', 'path' => '/orders/7', 'headers' => ['traceparent' => '00-'.str_repeat('a', 32).'-'.str_repeat('b', 16).'-01']]);
        $client->setRoute('/orders/{id}');
        $client->identify('42', ['plan' => 'pro']);
        $client->track('order_viewed', ['id' => 7]);
        $client->logger()->info('order {id} shown', ['id' => 7]);
        $client->startSpan('render', static fn () => null);
        $client->captureException(new \RuntimeException('fault test'));
        $client->endRequest(200);

        return 'page';
    }

    private function host(string $fault): string
    {
        if ($fault === 'down') {
            return 'http://127.0.0.1:'.self::freePort();
        }
        if ($fault === 'close' || $fault === 'not-http') {
            return $this->rawServer($fault === 'close' ? 'close' : 'garbage');
        }

        return 'http://127.0.0.1:'.self::$port.'/'.$fault;
    }
}
