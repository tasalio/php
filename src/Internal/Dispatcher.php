<?php

declare(strict_types=1);

namespace Tasalio\Internal;

use Tasalio\Transport\Response;
use Tasalio\Transport\Transport;
use Tasalio\Version;

/**
 * The send loop: pick a chunk, build a request, send it, act on the answer. The whole policy for a
 * 413, a 429 or a dropped connection lives here once, over a {@see Transport} that only moves bytes.
 *
 * Four queues, four endpoints, one loop. Events, errors, logs and spans are held and retried
 * independently, so a throttled event stream never delays a crash report. Logs and spans come last
 * and speak OTLP: a refusal there stops them and nothing else, a 429 or 5xx is retried within the
 * flush when its deadline allows (spec 15.3), and a host that did not answer for errors or events is
 * not asked again for them.
 *
 * Each queue has its own count; the bytes of all four share `maxQueueBytes`, and what goes first
 * when that is reached is the oldest span, then the oldest log, then the oldest event, and an error
 * only when nothing else is left (spec 16.1).
 *
 * Synchronous. A hold or a backoff is a time before which nothing in those categories is sent, and
 * a flush during it answers false at once; only an OTLP 429 or 5xx is retried after a short pause
 * inside the flush. A deadline bounds a whole flush,
 * which is how `close()` and the shutdown flush keep their promise about time.
 *
 * What `flush()` answers: true only when every record that was queued when it started was accepted
 * by the server. A record still held, retrying, refused, rejected inside a 202, or given up on makes
 * it false. Records queued while it runs are the next flush's business.
 *
 * @internal
 */
final class Dispatcher
{
    public const BATCH_CATEGORIES = ['event', 'identify'];
    public const ERROR_CATEGORIES = ['error'];
    public const LOG_CATEGORIES = ['log'];
    public const SPAN_CATEGORIES = ['span'];
    public const OTLP_CATEGORIES = ['log', 'span'];
    public const GZIP_THRESHOLD_BYTES = 1024;

    public const LOGS = '/v1/logs';
    public const TRACES = '/v1/traces';
    private const MAX_OTLP_RECORDS = 512;
    private const MAX_OTLP_REQUEST_BYTES = 1_000_000;
    /** The longest a wait the server asked for holds logs and spans. */
    private const MAX_OTLP_HOLD_SECONDS = 60;
    /** A 403 on OTLP: a monthly cap, a full disk or a key without the scope, none of which a retry an hour later costs. */
    private const OTLP_FORBIDDEN_HOLD_SECONDS = 3600;
    /** Retries of one OTLP request inside one flush, each after a short wait. */
    private const OTLP_INLINE_RETRIES = 2;
    /** How long the rest waits for a host that did not answer. */
    private const UNANSWERED_HOLD_SECONDS = 5;
    /** With less than this left of its deadline a flush starts no request. */
    private const MIN_REQUEST_SECONDS = 0.05;

    public readonly Queue $events;
    public readonly Queue $errors;
    public readonly Queue $logs;
    public readonly Queue $spans;
    public readonly Reports $reports;
    public readonly Backoff $backoff;

    private readonly Transport $transport;
    private readonly Clock $clock;
    private readonly string $host;
    private readonly string $key;
    private readonly int $maxQueueBytes;
    private readonly int $maxBatchSize;
    private readonly int $requestTimeoutMs;
    private bool $gzip;
    private bool $stopped = false;
    private bool $billingWarned = false;
    private bool $otlpStopped = false;
    private bool $sending = false;
    /** Attempts at a request carrying only the client report, which has no entry to count them on. */
    private int $reportAttempts = 0;
    /** Records in one request: halved after a timeout or a reset, restored once the server answers with a success or a refusal. */
    private int $batchSize;
    /** @var array{requests: int, bytes_raw: int, bytes_sent: int, queue_high_water: int} what sending cost since the last report */
    private array $overhead = ['requests' => 0, 'bytes_raw' => 0, 'bytes_sent' => 0, 'queue_high_water' => 0];

    /**
     * @param (\Closure(string): void)|null $onBilling a monthly cap was reached
     * @param SharedHold|null               $shared    where a hold is kept for the requests that follow this one
     */
    public function __construct(
        Options $o,
        private readonly Logger $logger,
        int $maxPendingErrors,
        private readonly ?\Closure $onBilling = null,
        private readonly string $resource = '{}',
        private readonly ?SharedHold $shared = null,
        ?callable $random = null,
    ) {
        $this->transport = $o->transport;
        $this->clock = $clock = $o->clock;
        $this->host = $o->host;
        $this->key = $o->key;
        $this->maxQueueBytes = $o->maxQueueBytes;
        $this->maxBatchSize = $this->batchSize = $o->maxBatchSize;
        $this->requestTimeoutMs = $o->requestTimeoutMs;
        $this->gzip = $o->gzip;
        $this->reports = new Reports();
        $this->events = new Queue($o->maxQueueSize, $this->reports);
        $this->errors = new Queue($maxPendingErrors, $this->reports);
        $this->logs = new Queue($o->maxQueueSize, $this->reports);
        $this->spans = new Queue($o->maxQueueSize, $this->reports);
        $this->backoff = new Backoff(static fn (): float => $clock->now() * 1000, $random);
    }

    /** Queue one record, then make room for it within `maxQueueBytes`. False when it cannot be encoded. */
    public function push(Queue $queue, string $category, mixed $item, string $channel = ''): bool
    {
        if (!$queue->push($category, $item, $channel)) {
            return false;
        }
        while ($this->events->waitingBytes() + $this->errors->waitingBytes() + $this->logs->waitingBytes() + $this->spans->waitingBytes() > $this->maxQueueBytes) {
            if (!($this->spans->evictOldest() || $this->logs->evictOldest() || $this->events->evictOldest() || $this->errors->evictOldest())) {
                break;
            }
        }
        $this->overhead['queue_high_water'] = max($this->overhead['queue_high_water'], $this->pending());

        return true;
    }

    public function isStopped(): bool
    {
        return $this->stopped;
    }

    public function pending(): int
    {
        return $this->events->count() + $this->errors->count() + $this->logs->count() + $this->spans->count();
    }

    public function otlpStopped(): bool
    {
        return $this->otlpStopped;
    }

    /** A whole request's worth of logs or spans is waiting, and nothing says to wait longer. */
    public function otlpDue(): bool
    {
        $due = static fn (Queue $q): bool => $q->count() >= self::MAX_OTLP_RECORDS || $q->bytes() >= self::MAX_OTLP_REQUEST_BYTES;

        return ($due($this->logs) || $due($this->spans)) && !$this->otlpStopped && !$this->backoff->isHeld(self::OTLP_CATEGORIES);
    }

    /** Whether a flush is running, and with it whatever the transport does. */
    public function isSending(): bool
    {
        return $this->sending;
    }

    /** Nothing else will ever be sent. */
    public function stop(): void
    {
        $this->stopped = true;
    }

    /** Give up on everything queued, counted under $reason. */
    public function abandon(string $reason): int
    {
        return $this->errors->discardAll($reason) + $this->events->discardAll($reason) + $this->logs->discardAll($reason) + $this->spans->discardAll($reason);
    }

    /**
     * @param float|null $deadline the clock's seconds after which no further request is started
     * @param bool       $lift     an explicit flush: what only the local backoff holds is tried again at once
     */
    public function flush(?float $deadline = null, bool $lift = false): bool
    {
        $outer = $this->sending;
        $this->sending = true;
        try {
            return $this->drain($deadline, $lift);
        } catch (\Throwable $error) {
            $this->logger->warn('flush failed unexpectedly', ['error' => $error->getMessage()]);

            return false;
        } finally {
            $this->sending = $outer;
        }
    }

    private function drain(?float $deadline, bool $lift): bool
    {
        if ($this->stopped) {
            return false;
        }
        foreach ($this->shared?->read() ?? [] as $category => [$seconds, $strikes, $kept]) {
            $this->backoff->resume($category, $seconds, $strikes, $kept);
        }
        if ($lift) {
            $this->backoff->lift();
        }
        $owedErrors = $this->errors->peek();
        $owedEvents = $this->events->peek();
        $owedLogs = $this->logs->peek();
        $owedSpans = $this->spans->peek();

        // Errors first: they are rarer, smaller, and the thing someone is paged about.
        $errors = $this->drainQueue($this->errors, $owedErrors, '/v1/errors', self::ERROR_CATEGORIES, Limits::MAX_ERROR_ITEMS, $deadline);
        $events = $this->drainQueue($this->events, $owedEvents, '/v1/batch', self::BATCH_CATEGORIES, $this->maxBatchSize, $deadline);
        $logs = $this->drainOtlp($this->logs, $owedLogs, self::LOGS, $deadline);
        $spans = $this->drainOtlp($this->spans, $owedSpans, self::TRACES, $deadline);

        // Nothing went to /v1/batch, but drops to report: a run where every error was a suppressed
        // repeat is exactly the run whose counts matter. They go out on their own.
        if ($owedEvents === [] && !$this->reports->isEmpty() && !$this->isStopped()) {
            $this->sendReport($deadline);
        }

        // A refused key or a redirect during this flush stops everything, whatever was accepted before it.
        return $errors && $events && $logs && $spans && !$this->isStopped();
    }

    /**
     * @param list<Entry> $owed
     */
    private function drainOtlp(Queue $queue, array $owed, string $endpoint, ?float $deadline): bool
    {
        if ($owed === [] || $this->otlpStopped) {
            return $owed === [];
        }

        return $this->drainQueue($queue, $owed, $endpoint, $endpoint === self::LOGS ? self::LOG_CATEGORIES : self::SPAN_CATEGORIES, self::MAX_OTLP_RECORDS, $deadline);
    }

    /** A request carrying only the client report. */
    private function sendReport(?float $deadline): void
    {
        if ($this->backoff->isHeld(self::BATCH_CATEGORIES) || $this->expired($deadline)) {
            return;
        }
        $this->sendChunk($this->events, [], '/v1/batch', self::BATCH_CATEGORIES, $deadline);
    }

    /**
     * A host that did not answer is not asked again for logs, nor, once the deadline went on waiting, for anything: the flush at shutdown must not wait for it a second time.
     *
     * @param list<string> $held categories that already wait for longer
     */
    private function unanswered(array $held, ?float $deadline): void
    {
        $rest = $this->expired($deadline) ? [...self::ERROR_CATEGORIES, ...self::BATCH_CATEGORIES, ...self::OTLP_CATEGORIES] : self::OTLP_CATEGORIES;
        $this->hold(array_values(array_diff($rest, $held)), self::UNANSWERED_HOLD_SECONDS, local: true);
    }

    /**
     * Hold here, and for the requests that follow this one.
     *
     * @param list<string> $categories
     */
    private function hold(array $categories, int $seconds = 0, bool $floor = false, bool $local = false): void
    {
        $this->backoff->hold($categories, $seconds, $floor, $local);
        $this->shared?->write($this->backoff->held($categories));
    }

    /**
     * @param list<string> $categories
     */
    private function succeeded(array $categories): void
    {
        $this->backoff->succeeded($categories);
        $this->shared?->clear($categories);
    }

    /**
     * @param list<Entry>  $owed
     * @param list<string> $categories
     */
    private function drainQueue(Queue $queue, array $owed, string $endpoint, array $categories, int $maxItems, ?float $deadline): bool
    {
        if ($owed === []) {
            return true;
        }
        // Counted by id: a queue of logs is thousands long, and this runs in the application's own request.
        $waiting = [];
        foreach ($owed as $entry) {
            $waiting[spl_object_id($entry)] = true;
        }
        $limit = min($maxItems, $this->batchSize);

        while (!$this->stopped && !$this->backoff->isHeld($categories) && !$this->expired($deadline)) {
            $remaining = array_values(array_filter($queue->peek(), static fn (Entry $entry): bool => isset($waiting[spl_object_id($entry)])));
            if ($remaining === []) {
                break;
            }
            $chunk = self::fitBytes(\array_slice($remaining, 0, $limit), self::isOtlp($endpoint) ? self::MAX_OTLP_REQUEST_BYTES : Limits::MAX_REQUEST_BYTES);
            $result = $this->sendChunk($queue, $chunk, $endpoint, $categories, $deadline);

            if ($result['kind'] === 'answered') {
                foreach ($result['accepted'] as $entry) {
                    unset($waiting[spl_object_id($entry)]);
                }
                $limit = min($maxItems, $this->batchSize);
                continue;
            }
            if ($result['kind'] === 'split') {
                if (\count($chunk) === 1) {
                    // One record that will never fit. Nothing to halve; let it go, and say so.
                    $queue->remove($chunk);
                    $this->reports->record('invalid', $chunk[0]->category);
                    $this->logger->warn("dropped one {$endpoint} record the server refused as too large");
                    $limit = min($maxItems, $this->batchSize);
                    continue;
                }
                $limit = max(1, intdiv(\count($chunk), 2));
                continue;
            }
            // Held, backing off, or stopped: whatever is left is not delivered by this flush.
            break;
        }

        return $waiting === [];
    }

    /**
     * @param list<Entry>  $entries
     * @param list<string> $categories
     *
     * @return array{kind: 'answered', accepted: list<Entry>}|array{kind: 'split'|'retry'|'stop'}
     */
    private function sendChunk(Queue $queue, array $entries, string $endpoint, array $categories, ?float $deadline): array
    {
        // Split before sending when the chunk is over the byte ceiling: a 413 costs a round trip.
        if (\count($entries) > 1 && array_sum(array_map(static fn (Entry $e): int => $e->bytes(), $entries)) > Limits::MAX_REQUEST_BYTES) {
            return ['kind' => 'split'];
        }

        $otlp = self::isOtlp($endpoint);
        $queue->lease($entries);
        try {
            $built = $this->build($endpoint, $entries, true);
            $gzip = $this->gzip;
            $inline = 0;

            while (true) {
                $delivery = $this->send($endpoint, $built['body'], $gzip, $deadline);
                $decision = $delivery['status'] === 0
                    ? ResponsePolicy::networkFailure()
                    : ResponsePolicy::decide($delivery['status'], $delivery['body'], $delivery['retryAfter'], $delivery['categories'], $delivery['contentType']);

                $wait = $otlp ? min($decision->wait, self::MAX_OTLP_HOLD_SECONDS) : $decision->wait;
                if ($decision->action === Decision::DROP || $decision->action === Decision::DEGRADE) {
                    $this->batchSize = $this->maxBatchSize;
                }
                if ($otlp && $delivery['retryAfter'] === 0 && \in_array($delivery['status'], [429, 502, 503, 504], true) && $inline < self::OTLP_INLINE_RETRIES) {
                    // OTLP/HTTP retries these with backoff; a short one fits inside the flush. A
                    // Retry-After the server sent is a hold, kept like any other.
                    $pause = 0.1 * 2 ** $inline;
                    if ($deadline === null || $this->clock->now() + $pause < $deadline - self::MIN_REQUEST_SECONDS) {
                        ++$inline;
                        $this->clock->sleep($pause);
                        continue;
                    }
                }

                if ($otlp && $delivery['status'] === 403) {
                    $this->hold(self::OTLP_CATEGORIES, self::OTLP_FORBIDDEN_HOLD_SECONDS);
                    $this->logger->warn("the server refused logs and traces ({$decision->code}); they are held for an hour, and other records still go");

                    return ['kind' => 'retry'];
                }
                if ($otlp && $delivery['status'] === 401) {
                    $this->stopOtlp($decision->code, $delivery['status']);

                    return ['kind' => 'stop'];
                }

                switch ($decision->action) {
                    case Decision::DROP:
                        $this->succeeded($categories);
                        $queue->remove($entries);
                        if ($decision->code === 'ok') {
                            if ($otlp) {
                                return ['kind' => 'answered', 'accepted' => $this->otlpRejected($endpoint, $delivery['body'], \count($entries)) ? [] : $entries];
                            }
                            $this->commitReport($built['taken']);
                            foreach (Diagnostics::lines($delivery['body']) as $line) {
                                $this->logger->warn($line);
                            }
                            $rejected = self::rejectedEntries($endpoint, $entries, $delivery['body']);
                            foreach ($rejected as $entry) {
                                $this->reports->record('invalid', $entry->category);
                            }

                            return ['kind' => 'answered', 'accepted' => array_values(array_filter($entries, static fn (Entry $e): bool => !\in_array($e, $rejected, true)))];
                        }
                        // Refused outright. The report rode in the refused body, so it is not committed, unless it was the whole body.
                        if ($entries === []) {
                            $this->commitReport($built['taken']);
                        }
                        $this->refused($endpoint, $decision->code, $entries);

                        return ['kind' => 'answered', 'accepted' => []];

                    case Decision::DEGRADE:
                        if ($gzip) {
                            $this->logger->warn('the server could not inflate a compressed request; compression is off for this client');
                            $this->gzip = false;
                            $gzip = false;
                            continue 2;
                        }
                        // Already uncompressed and still "invalid gzip": the body is the problem.
                        $this->succeeded($categories);
                        $queue->remove($entries);
                        $this->refused($endpoint, $decision->code, $entries);

                        return ['kind' => 'answered', 'accepted' => []];

                    case Decision::SHUTDOWN:
                        if ($otlp) {
                            $this->stopOtlp($decision->code, $delivery['status']);

                            return ['kind' => 'stop'];
                        }
                        $this->stopped = true;
                        if ($decision->code === 'redirect') {
                            $this->logger->error("the ingest host answered with a redirect ({$delivery['status']}); it was not followed, and nothing more will be sent from this client. Point host at the ingest URL itself");
                        } else {
                            $this->logger->error("the key was refused ({$decision->code}); nothing more will be sent");
                            // A refused key will never work, so its queue can never be delivered.
                            $this->abandon('send_error');
                        }

                        return ['kind' => 'stop'];

                    case Decision::SPLIT:
                        return ['kind' => 'split'];

                    case Decision::HOLD:
                        $held = ResponsePolicy::holdCategories($categories, $decision->categories);
                        $this->hold($held, $wait);
                        if ($otlp) {
                            $this->logger->warn("the server asked for less on {$endpoint} (".Bytes::truncate($decision->code, 128).'); sending is paused');
                        } elseif ($decision->billing) {
                            if (!$this->billingWarned) {
                                $this->billingWarned = true;
                                $this->logger->error("the monthly cap was reached ({$decision->code}); sending pauses, and is tried again at most every six hours");
                                if ($this->onBilling !== null) {
                                    ($this->onBilling)($decision->code);
                                }
                            }
                        } else {
                            $this->logger->debug("rate limited on {$endpoint} ({$decision->code}); holding ".implode(', ', $held));
                        }

                        return ['kind' => 'retry'];

                    default: // Decision::RETRY
                        if ($decision->code === ResponsePolicy::NOT_INGEST) {
                            // A portal's or a proxy's page: the queue is kept and none of its retries are used.
                            $this->logger->warn("{$endpoint} was answered by something other than the ingest host ({$delivery['status']}, an HTML page); sending is paused");
                            $this->hold($categories, $wait);

                            return ['kind' => 'retry'];
                        }
                        $network = $decision->code === 'network';
                        $attempts = $entries === [] ? ++$this->reportAttempts : 0;
                        foreach ($entries as $entry) {
                            ++$entry->attempts;
                            $attempts = max($attempts, $entry->attempts);
                        }
                        $budget = $network ? Backoff::MAX_NETWORK_ATTEMPTS : Backoff::MAX_ATTEMPTS;
                        if ($attempts >= $budget) {
                            $what = $entries === [] ? 'the client report' : \count($entries).' record(s)';
                            $this->logger->warn($network
                                ? "{$what} dropped after {$attempts} attempts with no answer from the server"
                                : "{$what} dropped after {$attempts} failed attempts ({$decision->code})");
                            foreach ($entries as $entry) {
                                $this->reports->record('send_error', $entry->category);
                            }
                            if ($entries === []) {
                                $this->commitReport($built['taken']);
                            }
                            $queue->remove($entries);
                            $this->succeeded($categories);
                            if ($network) {
                                $this->unanswered([], $deadline);
                            }

                            return ['kind' => 'answered', 'accepted' => []];
                        }
                        // The first answer that says "not stored" is retried by the next flush; a second
                        // one, a wait the server asked for, or no answer at all backs off. Under FPM the
                        // next flush is the next request's, which counts from one again: it waits too.
                        if ($network || $wait > 0 || $attempts > 1 || $this->shared !== null) {
                            $this->hold($categories, $wait, floor: true, local: $delivery['retryAfter'] === 0);
                        }
                        if ($network) {
                            $this->unanswered($categories, $deadline);
                        }

                        return ['kind' => 'retry'];
                }
            }
        } finally {
            $queue->release($entries);
        }
    }

    /**
     * The counts a request carried are settled: delivered, or given up with the request.
     *
     * @param array<string, int>|null $taken
     */
    private function commitReport(?array $taken): void
    {
        if ($taken !== null) {
            $this->reports->commit($taken);
            $this->reportAttempts = 0;
        }
    }

    /** A 200 whose partialSuccess says some records were not kept. OTLP does not say which, and they are not sent again. */
    private function otlpRejected(string $endpoint, mixed $body, int $sent): bool
    {
        $partial = \is_array($body) ? ($body['partialSuccess'] ?? null) : null;
        if (!\is_array($partial)) {
            return false;
        }
        $logs = $endpoint === self::LOGS;
        $count = $partial[$logs ? 'rejectedLogRecords' : 'rejectedSpans'] ?? 0;
        $rejected = is_numeric($count) ? (int) max(0, min($sent, (float) $count)) : 0;
        $message = \is_string($partial['errorMessage'] ?? null) ? Bytes::truncate($partial['errorMessage'], 512) : '';
        if ($rejected > 0) {
            $this->reports->record('invalid', $logs ? 'log' : 'span', $rejected);
            $this->logger->warn("the server rejected {$rejected} of {$sent} record(s) on {$endpoint}".($message === '' ? '' : ": {$message}"));
        } elseif ($message !== '') {
            $this->logger->warn("the server accepted what was sent to {$endpoint}, and says: {$message}");
        }

        return $rejected > 0;
    }

    /** Logs and spans alone: a key without the OTLP scope still sends events and errors. */
    private function stopOtlp(string $code, int $status): void
    {
        $this->otlpStopped = true;
        if ($code === 'redirect') {
            $this->logger->error("the ingest host answered an OTLP request with a redirect ({$status}); it was not followed, and no more logs or spans will be sent from this client");
        } else {
            $this->logger->error("the key was refused for logs and traces ({$code}); no more logs or spans will be sent. They need the secret key (tsl_sk_…)");
            $this->logs->discardAll('send_error');
            $this->spans->discardAll('send_error');
        }
    }

    private static function isOtlp(string $endpoint): bool
    {
        return $endpoint === self::LOGS || $endpoint === self::TRACES;
    }

    /**
     * @param list<Entry> $entries
     */
    private function refused(string $endpoint, string $code, array $entries): void
    {
        $this->logger->warn("the server refused a {$endpoint} request ({$code}); ".\count($entries).' record(s) dropped');
        foreach ($entries as $entry) {
            $this->reports->record('invalid', $entry->category);
        }
    }

    /**
     * One attempt, bounded, never throwing.
     *
     * @return array{status: int, body: mixed, retryAfter: int, categories: string|null, contentType: string|null}
     */
    private function send(string $endpoint, string $body, bool $gzip, ?float $deadline): array
    {
        $timeout = $this->requestTimeoutMs;
        if ($deadline !== null) {
            $timeout = (int) max(1, min($timeout, floor(($deadline - $this->clock->now()) * 1000)));
        }
        ++$this->overhead['requests'];
        $this->overhead['bytes_raw'] += \strlen($body);
        $headers = ['Content-Type' => 'application/json', 'Authorization' => 'Bearer '.$this->key, 'User-Agent' => Version::LIB.'/'.Version::VERSION];
        if ($gzip && \strlen($body) >= self::GZIP_THRESHOLD_BYTES && \function_exists('gzencode')) {
            $compressed = gzencode($body, 6);
            if (\is_string($compressed)) {
                $body = $compressed;
                $headers['Content-Encoding'] = 'gzip';
            }
        }

        $this->overhead['bytes_sent'] += \strlen($body);

        try {
            $response = $this->transport->send($this->host.$endpoint, $headers, $body, $timeout);
        } catch (\Throwable $error) {
            $this->logger->debug('the transport threw; treated as no answer', ['error' => $error->getMessage()]);
            $response = Response::none();
        }
        if ($response->interrupted) {
            // A large batch on a slow link times out the same way every time.
            $this->batchSize = max(1, intdiv($this->batchSize, 2));
        }

        $parsed = null;
        if ($response->body !== '') {
            try {
                $parsed = json_decode($response->body, true, 64, \JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $parsed = null;
            }
        }

        return [
            'status' => $response->status,
            'body' => $parsed,
            'retryAfter' => ResponsePolicy::parseRetryAfter($response->header('retry-after')),
            'categories' => $response->header('x-ratelimit-categories'),
            'contentType' => $response->header('content-type'),
        ];
    }

    /**
     * @param list<Entry> $entries
     *
     * @return array{body: string, taken: array<string, int>|null}
     */
    private function build(string $endpoint, array $entries, bool $withReport): array
    {
        if (self::isOtlp($endpoint)) {
            return ['body' => $this->otlpBody($endpoint, $entries), 'taken' => null];
        }
        $parts = [];
        if ($endpoint === '/v1/batch') {
            $batch = [];
            $identify = [];
            foreach ($entries as $entry) {
                if ($entry->category === 'identify') {
                    $identify[] = $entry->json;
                } else {
                    $batch[] = $entry->json;
                }
            }
            $parts[] = '"batch":['.implode(',', $batch).']';
            if ($identify !== []) {
                $parts[] = '"identify":['.implode(',', $identify).']';
            }
        } else {
            $parts[] = '"errors":['.implode(',', array_map(static fn (Entry $e): string => $e->json, $entries)).']';
        }

        // Who sent the request. The server files the client report under it, and without it every
        // count this SDK reports lands under an empty library name.
        $parts[] = '"context":'.json_encode(['$lib' => Version::LIB, '$lib_version' => Version::VERSION], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
        $parts[] = '"sent_at":"'.Clock::iso().'"';

        $taken = null;
        if ($withReport) {
            $report = $this->reports->snapshot();
            if ($report !== null) {
                $parts[] = '"client_report":'.json_encode($report['body'] + ['overhead' => $this->overhead], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
                $taken = $report['taken'];
                $this->overhead = ['requests' => 0, 'bytes_raw' => 0, 'bytes_sent' => 0, 'queue_high_water' => $this->pending()];
            }
        }

        return ['body' => '{'.implode(',', $parts).'}', 'taken' => $taken];
    }

    /**
     * An OTLP/JSON export request: one resource, and a scope for each channel (logs) or the SDK (spans).
     *
     * @param list<Entry> $entries
     */
    private function otlpBody(string $endpoint, array $entries): string
    {
        $logs = $endpoint === self::LOGS;
        $channels = [];
        foreach ($entries as $entry) {
            $channels[$logs ? $entry->channel : Version::LIB][] = $entry->json;
        }
        $scopes = [];
        foreach ($channels as $name => $records) {
            $scope = json_encode(['name' => (string) $name, 'version' => Version::VERSION], \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE);
            $scopes[] = '{"scope":'.$scope.',"'.($logs ? 'logRecords' : 'spans').'":['.implode(',', $records).']}';
        }

        return '{"'.($logs ? 'resourceLogs' : 'resourceSpans').'":[{"resource":'.$this->resource.',"'.($logs ? 'scopeLogs' : 'scopeSpans').'":['.implode(',', $scopes).']}]}';
    }

    private function expired(?float $deadline): bool
    {
        return $deadline !== null && $this->clock->now() >= $deadline - self::MIN_REQUEST_SECONDS;
    }

    /**
     * At most as many leading entries as fit $max bytes, and always at least one.
     *
     * @param list<Entry> $entries
     *
     * @return list<Entry>
     */
    private static function fitBytes(array $entries, int $max): array
    {
        $bytes = 0;
        $count = 0;
        foreach ($entries as $entry) {
            if ($count > 0 && $bytes + $entry->bytes() > $max) {
                break;
            }
            $bytes += $entry->bytes();
            ++$count;
        }

        return \array_slice($entries, 0, $count);
    }

    /**
     * The entries a 202 says were not kept. `errors[].index` counts positions in the body's `batch`
     * array (identify entries are reported separately) or its `errors` array.
     *
     * @param list<Entry> $entries
     *
     * @return list<Entry>
     */
    private static function rejectedEntries(string $endpoint, array $entries, mixed $body): array
    {
        if (!\is_array($body) || !\is_array($body['errors'] ?? null)) {
            return [];
        }
        $positional = $endpoint === '/v1/batch'
            ? array_values(array_filter($entries, static fn (Entry $e): bool => $e->category !== 'identify'))
            : $entries;
        $out = [];
        foreach ($body['errors'] as $rejection) {
            $index = \is_array($rejection) ? ($rejection['index'] ?? null) : null;
            if (\is_int($index) && isset($positional[$index]) && !\in_array($positional[$index], $out, true)) {
                $out[] = $positional[$index];
            }
        }

        return $out;
    }
}
