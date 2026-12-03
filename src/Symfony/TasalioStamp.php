<?php

declare(strict_types=1);

namespace Tasalio\Symfony;

use Symfony\Component\Messenger\Stamp\StampInterface;

/**
 * The trace and identity a message carries to the worker that handles it.
 *
 * @internal wired up by the bundle or the service provider
 */
final class TasalioStamp implements StampInterface
{
    /**
     * @param array<string, string> $carried what {@see \Tasalio\Client::carry()} gave
     */
    public function __construct(public readonly array $carried)
    {
    }
}
