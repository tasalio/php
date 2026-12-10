<?php

declare(strict_types=1);

namespace Tasalio\Tests\Spec;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tasalio\Internal\ResponsePolicy;
use Tasalio\Tests\Support\RawServer;
use Tasalio\Transport\CurlTransport;

/**
 * Every row of `spec/fixtures/responses.json` through the decision function, headers included:
 * the action, the wait, the categories a hold covers, and whether it is a billing hold. A row with a
 * `fault` goes through the real transport first, against a socket that misbehaves that way. A row's
 * `client` override is for client runtimes; this is a backend.
 */
final class ResponsesTest extends TestCase
{
    use RawServer;

    private const NOW = 1_800_000_000;
    private const TIMEOUT_MS = 400;

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function cases(): array
    {
        return SpecFile::cases('fixtures/responses.json');
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('cases')]
    public function testDecidesLikeTheContract(array $case): void
    {
        self::assertIsInt($case['status']);
        self::assertIsString($case['action']);
        $headers = $case['headers'] ?? [];
        self::assertIsArray($headers);
        $retryAfter = self::header($headers, 'Retry-After');
        $categories = self::header($headers, 'X-RateLimit-Categories');

        if (isset($case['fault'])) {
            self::assertIsString($case['fault']);
            $transport = new CurlTransport();
            $host = $this->rawServer($case['fault'], \is_int($case['ms'] ?? null) ? $case['ms'] : 0);
            $started = microtime(true);
            $response = $transport->send($host.'/v1/batch', ['Content-Type' => 'application/json'], '{"batch":[]}', self::TIMEOUT_MS);
            $seen = $response->status;
            self::assertLessThan(self::TIMEOUT_MS / 1000 + 0.25, microtime(true) - $started, 'the request went past its one deadline');
            if ($case['fault'] === 'close-idle-sockets') {
                // The retry the row describes is the transport's own: the next request on that connection is answered.
                self::assertSame(202, $seen);
                self::assertSame(202, $transport->send($host.'/v1/batch', ['Content-Type' => 'application/json'], '{"batch":[]}', self::TIMEOUT_MS)->status);

                return;
            }
            self::assertSame(0, $seen, 'a response that never finished is no answer, whatever its status line said');
            // A timeout or a reset halves the next batch; bytes that are not HTTP are neither.
            self::assertSame($case['fault'] !== 'garbage', $response->interrupted, 'a timeout or a reset');
        }

        $decision = $case['status'] === 0 || isset($case['fault'])
            ? ResponsePolicy::networkFailure()
            : ResponsePolicy::decide($case['status'], $case['body'] ?? null, ResponsePolicy::parseRetryAfter($retryAfter, self::NOW), $categories, self::header($headers, 'Content-Type'));

        self::assertSame($case['action'], $decision->action);
        if (isset($case['degrade'])) {
            self::assertSame($case['degrade'], $decision->degrade);
        }
        if (($case['wait'] ?? null) === 'network') {
            // Not ingest's answer: the queue is kept, no retry is used up, and sending waits five minutes.
            self::assertSame(ResponsePolicy::NOT_INGEST, $decision->code);
            self::assertSame(300, $decision->wait);
        } elseif (\array_key_exists('wait', $case)) {
            // "escalating" means no server wait: the local schedule decides.
            self::assertSame($case['wait'] === 'escalating' ? 0 : $case['wait'], $decision->wait);
        }
        if (isset($case['categories'])) {
            $endpoint = \is_string($case['endpoint'] ?? null) ? $case['endpoint'] : '/v1/batch';
            self::assertSame($case['categories'], ResponsePolicy::holdCategories(ResponsePolicy::endpointCategories($endpoint), $decision->categories));
        }
        self::assertSame($case['billing'] ?? false, $decision->billing);
    }

    public function testRetryAfterForms(): void
    {
        self::assertSame(0, ResponsePolicy::parseRetryAfter(null));
        self::assertSame(0, ResponsePolicy::parseRetryAfter(''));
        self::assertSame(0, ResponsePolicy::parseRetryAfter('soon'));
        self::assertSame(0, ResponsePolicy::parseRetryAfter('-5'));
        self::assertSame(2, ResponsePolicy::parseRetryAfter('1.5'));
        self::assertSame(0, ResponsePolicy::parseRetryAfter(gmdate('D, d M Y H:i:s \G\M\T', self::NOW - 60), self::NOW));
    }

    /**
     * @param array<mixed> $headers
     */
    private static function header(array $headers, string $name): ?string
    {
        $value = $headers[$name] ?? null;
        if (!\is_string($value)) {
            return null;
        }
        if (preg_match('/^<<now\+(\d+)s as HTTP-date>>$/', $value, $m) === 1) {
            return gmdate('D, d M Y H:i:s \G\M\T', self::NOW + (int) $m[1]);
        }

        return $value;
    }
}
