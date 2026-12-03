<?php

declare(strict_types=1);

namespace Tasalio\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tasalio\Client;
use Tasalio\Tests\Support\IngestServer;

/**
 * Logs over a real socket, next to events: every answer the log endpoint can give, the event it must
 * not touch, and how long it may take.
 */
final class LogsDeliveryTest extends TestCase
{
    use IngestServer;

    /** @var list<string> */
    private array $lines = [];

    /**
     * @return array<array-key, array{string, bool, list<string>}>
     */
    public static function answers(): array
    {
        return [
            '200' => ['logs-ok', true, []],
            '200 with partialSuccess' => ['logs-partial', false, ['warning: [tasalio] the server rejected 2 of 3 record(s) on /v1/logs: too old']],
            '403' => ['logs-forbidden', false, ['error: [tasalio] the key was refused for logs and traces (forbidden); no more logs or spans will be sent. They need the secret key (tsl_sk_…)']],
            '429 with a day of Retry-After' => ['logs-limited', false, ['warning: [tasalio] the server asked for less on /v1/logs (monthly_cap_exceeded); sending is paused']],
        ];
    }

    /**
     * @param list<string> $lines
     */
    #[DataProvider('answers')]
    public function testAnAnswerDecidesForLogsAlone(string $mode, bool $delivered, array $lines): void
    {
        $client = $this->client($mode);
        $client->track('before');
        foreach (['one', 'two', 'three'] as $line) {
            $client->log('info', $line, ['padding' => str_repeat('x', 500)]);
        }
        $started = microtime(true);
        self::assertSame($delivered, $client->flush());
        $client->track('after');
        $client->flush();
        $client->close();
        self::assertLessThan(1.5, microtime(true) - $started);

        $sent = array_count_values(array_map(static fn (array $hit): string => \is_string($hit['uri']) ? $hit['uri'] : '', self::hits()));
        self::assertSame(1, $sent["/{$mode}/v1/logs"], 'asked once');
        $events = array_filter(self::hits(), static fn (array $hit): bool => $hit['uri'] === "/{$mode}/v1/batch" && \is_array($hit['body']) && ($hit['body']['batch'] ?? []) !== []);
        self::assertCount(2, $events);
        foreach (self::hits() as $hit) {
            self::assertSame($hit['uri'] === "/{$mode}/v1/logs" ? 'tsl_sk_test' : 'tsl_sk_test', $hit['key']);
        }
        $logs = array_values(array_filter(self::hits(), static fn (array $hit): bool => $hit['uri'] === "/{$mode}/v1/logs"));
        self::assertSame('gzip', $logs[0]['encoding']);
        self::assertSame($lines, array_values(array_filter($this->lines, static fn (string $line): bool => !str_contains($line, 'close()'))));
    }

    public function testAHangIsBoundedByTheShutdownDeadlineAndCostsNoEvent(): void
    {
        $client = $this->client('logs-hang', ['shutdownTimeoutMs' => 800]);
        $client->track('delivered');
        $client->captureMessage('delivered');
        $client->log('info', 'never answered');

        $started = microtime(true);
        self::assertFalse($client->close());
        $took = microtime(true) - $started;
        self::assertGreaterThan(0.5, $took);
        self::assertLessThan(1.2, $took);
        self::assertContains('/logs-hang/v1/batch', array_column(self::hits(), 'uri'));
        self::assertContains('/logs-hang/v1/errors', array_column(self::hits(), 'uri'));
    }

    public function testAFlushOfLogsAloneIsBoundedTooAndNotRepeated(): void
    {
        $client = $this->client('logs-hang', ['shutdownTimeoutMs' => 800, 'requestTimeoutMs' => 5000]);
        $client->log('info', 'never answered');

        $started = microtime(true);
        self::assertFalse($client->flush());
        self::assertFalse($client->close());
        self::assertLessThan(1.2, microtime(true) - $started);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function client(string $mode, array $options = []): Client
    {
        return new Client([
            'key' => 'tsl_sk_test',
            'host' => 'http://127.0.0.1:'.self::$port.'/'.$mode,
            'autoFlush' => false,
            'logger' => function (string $level, string $message): void {
                $this->lines[] = "{$level}: {$message}";
            },
            ...$options,
        ]);
    }
}
