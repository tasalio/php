<?php

declare(strict_types=1);

namespace Tasalio\Internal;

/**
 * Two clocks. Timestamps come from the wall clock, the way the server reads them: UTC, millisecond
 * precision, `Z`. Holds, rate valves, deadlines, durations and waits come from the monotonic one, so
 * a wall clock set back an hour does not stop sending for an hour.
 *
 * @internal
 */
final class Clock
{
    /**
     * @param (\Closure(): float)|null     $monotonic seconds; the system's when not given
     * @param (\Closure(float): void)|null $wait      the system's sleep when not given
     */
    public function __construct(private readonly ?\Closure $monotonic = null, private readonly ?\Closure $wait = null)
    {
    }

    public static function iso(?float $unixSeconds = null): string
    {
        $at = $unixSeconds ?? microtime(true);
        $whole = (int) floor($at);
        $millis = (int) floor(($at - $whole) * 1000);

        return gmdate('Y-m-d\TH:i:s', $whole).\sprintf('.%03dZ', $millis);
    }

    /** Monotonic seconds. */
    public function now(): float
    {
        return $this->monotonic !== null ? ($this->monotonic)() : hrtime(true) / 1e9;
    }

    public function sleep(float $seconds): void
    {
        if ($this->wait !== null) {
            ($this->wait)($seconds);
        } elseif ($seconds > 0) {
            usleep((int) ($seconds * 1_000_000));
        }
    }
}
