<?php

declare(strict_types=1);

namespace Tasalio\Internal;

use Tasalio\Transport\Response;
use Tasalio\Version;

/**
 * Check-ins waiting to be sent, in the order they were made (spec section 11).
 *
 * A ping never makes its job wait: it is queued, and goes with the next flush, which for a web
 * request is after the response and for a scheduled task is when it ends. The one at the head is
 * tried up to three times before the next goes, so a `start` never lands after its finish.
 *
 * @internal
 */
final class Heartbeats
{
    public const MAX_OUTPUT_BYTES = 10_000;
    private const MAX_WAITING = 100;
    private const MAX_ATTEMPTS = 3;
    /** Seconds before the second and the third attempt. */
    private const RETRY_WAITS = [1, 2];
    /** A ping is small, and waits less than a batch does. */
    private const TIMEOUT_MS = 5000;
    private const MIN_REQUEST_SECONDS = 0.05;

    /** @var list<array{id: string, url: string, headers: array<string, string>, body: string, attempts: int}> */
    private array $waiting = [];
    /** @var array<string, true> handles and tokens the server does not know */
    private array $unknown = [];

    public function __construct(private readonly Options $o, private readonly Logger $logger)
    {
    }

    public function count(): int
    {
        return \count($this->waiting);
    }

    public function knows(string $id): bool
    {
        return !isset($this->unknown[$id]);
    }

    /**
     * A check-in by handle: `POST /v1/check-ins` with the secret key.
     *
     * @param array<string, mixed> $body
     */
    public function handle(string $handle, array $body): void
    {
        $this->push($handle, '/v1/check-ins', ['Content-Type' => 'application/json', 'Authorization' => 'Bearer '.$this->o->key], json_encode($body, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /** A ping by token. The token is its only credential, so it carries no key. */
    public function token(string $token, string $signal, ?string $runId, string $output): void
    {
        $this->push($token, '/v1/check-ins/'.$token.($signal === '' ? '' : '/'.$signal).($runId === null ? '' : '?rid='.$runId), ['Content-Type' => 'text/plain'], $output);
    }

    /**
     * @param float|null $deadline the clock's seconds after which nothing more is sent
     *
     * @return bool whether nothing is left waiting
     */
    public function flush(?float $deadline): bool
    {
        $clock = $this->o->clock;
        while ($this->waiting !== []) {
            $ping = $this->waiting[0];
            if (isset($this->unknown[$ping['id']])) {
                array_shift($this->waiting);
                continue;
            }
            $left = $deadline === null ? \INF : $deadline - $clock->now();
            if ($left < self::MIN_REQUEST_SECONDS) {
                return false;
            }
            try {
                $response = $this->o->transport->send($this->o->host.$ping['url'], $ping['headers'] + ['User-Agent' => Version::LIB.'/'.Version::VERSION], $ping['body'], (int) max(1, min(self::TIMEOUT_MS, $this->o->requestTimeoutMs, $left * 1000)));
            } catch (\Throwable) {
                $response = Response::none();
            }
            $status = $response->status;
            if ($status === 0 || $status === 408 || $status >= 500) {
                $attempts = ++$this->waiting[0]['attempts'];
                if ($attempts >= self::MAX_ATTEMPTS) {
                    array_shift($this->waiting);
                    $this->logger->warn("a check-in for \"{$ping['id']}\" was given up after {$attempts} attempts (".($status === 0 ? 'no answer' : 'HTTP '.$status).')');
                    continue;
                }
                $wait = self::RETRY_WAITS[$attempts - 1];
                if ($deadline !== null && $clock->now() + $wait > $deadline - self::MIN_REQUEST_SECONDS) {
                    // Still at the head: the next flush goes on with it, before anything made after it.
                    return false;
                }
                $clock->sleep($wait);
                continue;
            }
            array_shift($this->waiting);
            $answer = json_decode($response->body, true, 8);
            $said = static fn (string $key): string => \is_array($answer) && \is_scalar($answer[$key] ?? null) ? Bytes::truncate((string) $answer[$key], 256) : '';
            if ($status >= 200 && $status < 300) {
                if ($said('config_refused') !== '') {
                    $this->logger->warn("the monitor settings sent for \"{$ping['id']}\" were not applied: ".$said('config_refused').'. The check-in itself counted');
                }
            } elseif ($status === 404) {
                $this->unknown[$ping['id']] = true;
                $this->logger->error("no heartbeat is called \"{$ping['id']}\" in this project, and the check-in carried no monitor to create it; nothing more is sent for it from this process");
            } elseif ($status === 429) {
                $this->logger->warn("a check-in for \"{$ping['id']}\" was rate limited and is not sent again");
            } else {
                $this->logger->error("a check-in for \"{$ping['id']}\" was refused (HTTP {$status}".($said('error') === '' ? '' : ', '.$said('error')).($said('message') === '' ? '' : ': '.$said('message')).')');
            }
        }

        return true;
    }

    /**
     * @param array<string, string> $headers
     */
    private function push(string $id, string $url, array $headers, string $body): void
    {
        if (\count($this->waiting) >= self::MAX_WAITING) {
            // The newest goes: dropping the oldest could lose a start whose finish is still sent.
            $this->logger->warn('more than '.self::MAX_WAITING." check-ins are waiting; one for \"{$id}\" was dropped");

            return;
        }
        $this->waiting[] = ['id' => $id, 'url' => $url, 'headers' => $headers, 'body' => $body, 'attempts' => 0];
    }
}
