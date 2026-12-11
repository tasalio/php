<?php

declare(strict_types=1);

namespace Tasalio;

/**
 * A worker's heartbeat, from {@see Client::startHeartbeat()}: `ok` once at the start, and again
 * each interval for as long as the worker runs.
 *
 * PHP has no timer, so a ping that is due goes when the client next runs: at `tick()`, at a
 * capture, or at a flush. Call `tick()` once per unit of work; from then on a ping goes only when
 * there was a tick since the one before, so a worker stuck in one job goes silent.
 */
final class Heartbeat
{
    private bool $ticks = false;
    private bool $ticked = false;
    private bool $stopped = false;

    /**
     * @internal made by the client
     *
     * @param \Closure(): void $poll
     */
    public function __construct(private readonly float $intervalSeconds, private float $dueAt, private readonly \Closure $poll)
    {
    }

    public function tick(): void
    {
        $this->ticks = $this->ticked = true;
        ($this->poll)();
    }

    /** Nothing more is sent. */
    public function stop(): void
    {
        $this->stopped = true;
    }

    /** @internal whether a ping goes now; asking moves on to the next interval */
    public function due(float $now): bool
    {
        if ($this->stopped || $now < $this->dueAt) {
            return false;
        }
        // After a gap the next ping is an interval away, not due at once to catch up.
        $this->dueAt = max($this->dueAt, $now) + $this->intervalSeconds;
        $alive = !$this->ticks || $this->ticked;
        $this->ticked = false;

        return $alive;
    }

    /** @internal */
    public function isStopped(): bool
    {
        return $this->stopped;
    }
}
