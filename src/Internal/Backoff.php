<?php

declare(strict_types=1);

namespace Tasalio\Internal;

/**
 * Per-category holds and retry timing.
 *
 * Holding per category is what stops a throttled analytics batch from stalling a crash report:
 * events and errors are separate products with separate budgets.
 *
 * Two kinds of wait, because two answers look alike and are not:
 *
 *   - A hold (429) waits exactly as long as the server said, or on the local schedule when it said
 *     nothing. The server knows its own bucket.
 *   - A retry (503, 5xx, no answer) treats the server's wait as a floor under an exponential
 *     schedule with ±50% jitter, capped at thirty minutes.
 *
 * Nothing here sleeps. A PHP request cannot wait out a hold, so a hold is only a time before which
 * nothing in those categories is sent, checked at the next flush. An explicit flush lifts what only
 * the local schedule holds, the 10 s floor of a 503 or a 408 without `Retry-After` included; a wait
 * the server set, a monthly cap and a page that did not come from ingest still hold.
 *
 * @internal
 */
final class Backoff
{
    public const MAX_ATTEMPTS = 10;
    public const MAX_NETWORK_ATTEMPTS = 3;
    private const BASE_MS = 3_000;
    private const CAP_MS = 30 * 60_000;
    /** The longest any server-supplied wait is honoured for. */
    private const SERVER_CAP_MS = 6 * 3_600_000;

    /** @var array<string, float> category => held until, in milliseconds */
    private array $until = [];
    /** @var array<string, float> category => until when the server's part of that hold lasts, in milliseconds */
    private array $kept = [];
    /** @var array<string, int> */
    private array $strikes = [];

    /** @var callable(): float */
    private $now;
    /** @var callable(): float */
    private $random;

    /**
     * @param (callable(): float)|null $now    monotonic milliseconds
     * @param (callable(): float)|null $random in [0, 1)
     */
    public function __construct(?callable $now = null, ?callable $random = null)
    {
        $this->now = $now ?? static fn (): float => hrtime(true) / 1e6;
        $this->random = $random ?? static fn (): float => random_int(0, (1 << 53) - 1) / (1 << 53);
    }

    /**
     * @param list<string> $categories
     */
    public function isHeld(array $categories): bool
    {
        $now = ($this->now)();
        foreach ($categories as $category) {
            if (($this->until[$category] ?? 0) > $now) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $categories
     * @param int          $seconds    the server's wait when it gave one; 0 for the local schedule
     * @param bool         $floor      never wait less than the local schedule either
     * @param bool         $local      $seconds is a floor of the SDK's own, which an explicit flush lifts
     */
    public function hold(array $categories, int $seconds = 0, bool $floor = false, bool $local = false): void
    {
        $now = ($this->now)();
        foreach ($categories as $category) {
            $strikes = ($this->strikes[$category] ?? 0) + 1;
            $this->strikes[$category] = $strikes;
            $server = $seconds > 0 ? min($seconds * 1000, self::SERVER_CAP_MS) : 0;
            $wait = $floor ? max($server, $this->schedule($strikes)) : ($server > 0 ? $server : $this->schedule($strikes));
            $this->until[$category] = max($this->until[$category] ?? 0, $now + $wait);
            if ($server > 0 && !$local) {
                $this->kept[$category] = max($this->kept[$category] ?? 0, $now + $server);
            }
        }
    }

    /** What only the local schedule holds is over; a wait the server set is not. */
    public function lift(): void
    {
        $this->until = $this->kept;
    }

    /**
     * What is left of these categories' holds, to share with the requests that follow.
     *
     * @param list<string> $categories
     *
     * @return array<string, array{float, int, float}> category => [seconds left, strikes, seconds left of the server's part]
     */
    public function held(array $categories): array
    {
        $now = ($this->now)();
        $out = [];
        foreach ($categories as $category) {
            if (($this->until[$category] ?? 0) > $now) {
                $out[$category] = [($this->until[$category] - $now) / 1000, $this->strikes[$category] ?? 0, max(0, ($this->kept[$category] ?? 0) - $now) / 1000];
            }
        }

        return $out;
    }

    /** A hold another request saw: kept as it was left, never shortened. */
    public function resume(string $category, float $seconds, int $strikes, float $kept): void
    {
        $now = ($this->now)();
        $this->until[$category] = max($this->until[$category] ?? 0, $now + $seconds * 1000);
        $this->strikes[$category] = max($this->strikes[$category] ?? 0, $strikes);
        if ($kept > 0) {
            $this->kept[$category] = max($this->kept[$category] ?? 0, $now + $kept * 1000);
        }
    }

    /**
     * @param list<string> $categories
     */
    public function succeeded(array $categories): void
    {
        foreach ($categories as $category) {
            unset($this->strikes[$category], $this->until[$category], $this->kept[$category]);
        }
    }

    /** 3 s, 6 s, 12 s … capped at 30 min, each ±50%. */
    public function schedule(int $strikes): int
    {
        $raw = min(self::CAP_MS, self::BASE_MS * 2 ** max(0, $strikes - 1));
        $jitter = (($this->random)() - 0.5) * $raw;

        return (int) max(self::BASE_MS / 2, ceil($raw + $jitter));
    }
}
