<?php

declare(strict_types=1);

namespace Tasalio\Internal;

/**
 * A bounded, ordered buffer of records waiting to be sent.
 *
 * Bounded by count here and by bytes across every queue in the {@see Dispatcher}, because a worker
 * can run for months: an unbounded queue trades a visible dropped-record count for an invisible
 * memory leak. Overflow drops the oldest; in analytics the newest data is what someone is waiting
 * to see. A drop costs the same whatever the queue holds.
 *
 * Events and identify entries share one queue so ordering survives: an identify must not overtake
 * the events it explains. Errors, logs and spans each have their own, so a storm of one never
 * evicts another.
 *
 * Leased, not taken, while in flight: a chunk being sent stays queued until the server's answer
 * decides its fate, so a failure anywhere between building the request and reading the response
 * cannot lose it. The bounds apply to what is waiting.
 *
 * @internal
 */
final class Queue
{
    /** @var array<int, Entry> by Entry::$seq, oldest first */
    private array $items = [];
    /** @var array<int, true> */
    private array $leased = [];
    private int $next = 0;
    private int $size = 0;
    private int $leasedSize = 0;

    public function __construct(
        private readonly int $maxItems,
        private readonly Reports $reports,
    ) {
    }

    public function count(): int
    {
        return \count($this->items);
    }

    public function bytes(): int
    {
        return $this->size;
    }

    /** What the bounds apply to: everything not in flight. */
    public function waitingBytes(): int
    {
        return $this->size - $this->leasedSize;
    }

    public function isEmpty(): bool
    {
        return $this->items === [];
    }

    /** Seal and append. False when the record cannot be encoded; nothing is queued then. */
    public function push(string $category, mixed $item, string $channel = ''): bool
    {
        $entry = Entry::seal($category, $item, $channel);
        if ($entry === null) {
            return false;
        }
        $entry->seq = $this->next++;
        $this->items[$entry->seq] = $entry;
        $this->size += $entry->bytes();
        $this->trim();

        return true;
    }

    /**
     * @param list<Entry> $entries
     */
    public function lease(array $entries): void
    {
        foreach ($entries as $entry) {
            if (isset($this->leased[$entry->seq]) || ($this->items[$entry->seq] ?? null) !== $entry) {
                continue;
            }
            $this->leased[$entry->seq] = true;
            $this->leasedSize += $entry->bytes();
        }
    }

    /**
     * @param list<Entry> $entries
     */
    public function release(array $entries): void
    {
        foreach ($entries as $entry) {
            if (isset($this->leased[$entry->seq]) && ($this->items[$entry->seq] ?? null) === $entry) {
                unset($this->leased[$entry->seq]);
                $this->leasedSize -= $entry->bytes();
            }
        }
        // What arrived during the request may now be over the bounds.
        $this->trim();
    }

    /**
     * Remove exactly these entries, wherever they are now.
     *
     * @param list<Entry> $entries
     */
    public function remove(array $entries): void
    {
        foreach ($entries as $entry) {
            if (($this->items[$entry->seq] ?? null) !== $entry) {
                continue;
            }
            unset($this->items[$entry->seq]);
            $this->size -= $entry->bytes();
            if (isset($this->leased[$entry->seq])) {
                unset($this->leased[$entry->seq]);
                $this->leasedSize -= $entry->bytes();
            }
        }
    }

    /**
     * @return list<Entry>
     */
    public function peek(): array
    {
        return array_values($this->items);
    }

    /** Empty the queue, counting every record under $reason. */
    public function discardAll(string $reason): int
    {
        $count = \count($this->items);
        foreach ($this->items as $entry) {
            $this->reports->record($reason, $entry->category);
        }
        $this->items = [];
        $this->leased = [];
        $this->size = 0;
        $this->leasedSize = 0;

        return $count;
    }

    /** Drop the oldest record not in flight, counted as an overflow. False when there is none. */
    public function evictOldest(): bool
    {
        foreach ($this->items as $seq => $entry) {
            // One in flight is decided by the server's answer.
            if (isset($this->leased[$seq])) {
                continue;
            }
            unset($this->items[$seq]);
            $this->size -= $entry->bytes();
            $this->reports->record('queue_overflow', $entry->category);

            return true;
        }

        return false;
    }

    private function trim(): void
    {
        while (\count($this->items) - \count($this->leased) > $this->maxItems && $this->evictOldest()) {
        }
    }
}
