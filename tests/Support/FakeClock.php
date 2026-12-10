<?php

declare(strict_types=1);

namespace Tasalio\Tests\Support;

use Tasalio\Internal\Clock;

/** The real clock, moved ahead by a test. A wait is recorded and takes no time. */
final class FakeClock
{
    public float $ahead = 0.0;
    /** @var list<float> */
    public array $slept = [];
    public readonly Clock $clock;

    public function __construct()
    {
        $this->clock = new Clock(
            fn (): float => hrtime(true) / 1e9 + $this->ahead,
            function (float $seconds): void {
                $this->slept[] = $seconds;
            },
        );
    }
}
