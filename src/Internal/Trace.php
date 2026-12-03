<?php

declare(strict_types=1);

namespace Tasalio\Internal;

/**
 * One trace as this process sees it, shared by every scope forked inside one unit of work: its
 * id, the sampling decision made at its root or taken from the caller, and how many spans it
 * has recorded.
 *
 * @internal
 */
final class Trace
{
    public const MAX_SPANS = 1000;

    public int $spans = 0;

    public function __construct(
        public readonly string $id,
        public ?bool $sampled = null,
        public readonly ?string $remoteParent = null,
    ) {
    }

    public static function fresh(): self
    {
        return new self(bin2hex(random_bytes(16)));
    }
}
