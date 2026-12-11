<?php

declare(strict_types=1);

namespace Tasalio\Internal;

/**
 * A hold that outlives the request that met it. A PHP web request starts with no memory of the last
 * one, so without this every request during an outage waits for its own timeout, and every request
 * after a 429 earns another.
 *
 * Kept in APCu when it is on, else in one small file in the temp directory, under a name made from
 * the host and the key. It holds times and strike counts and nothing else: for each category, until
 * when it is held, its strikes, and until when the server's part of the hold lasts. A store that cannot be
 * read or written is the same as no hold.
 *
 * @internal
 */
final class SharedHold
{
    /** No stored hold is believed for longer: a wall clock set back must not park the queue. */
    private const MAX_SECONDS = ResponsePolicy::MONTHLY_HOLD_SECONDS;

    private readonly string $id;
    private readonly bool $apcu;
    private bool $stored = false;

    /**
     * @param string|null $directory where the file goes; APCu is not used when one is given
     */
    public function __construct(string $host, string $key, private readonly ?string $directory = null)
    {
        $this->id = 'tasalio-hold-'.substr(hash('sha256', $host."\0".$key), 0, 32);
        $this->apcu = $directory === null && \function_exists('apcu_enabled') && apcu_enabled();
    }

    /**
     * @return array<string, array{float, int, float}> category => [seconds left, strikes, seconds left of the server's part]
     */
    public function read(): array
    {
        $now = microtime(true);
        $out = [];
        foreach ($this->load() as $category => [$until, $strikes, $kept]) {
            if ($until > $now) {
                $out[$category] = [min($until - $now, self::MAX_SECONDS), $strikes, min(max(0, $kept - $now), self::MAX_SECONDS)];
            }
        }
        $this->stored = $out !== [];

        return $out;
    }

    /**
     * @param array<string, array{float, int, float}> $held category => [seconds left, strikes, seconds left of the server's part]
     */
    public function write(array $held): void
    {
        if ($held === []) {
            return;
        }
        $now = microtime(true);
        $all = array_filter($this->load(), static fn (array $entry): bool => $entry[0] > $now);
        foreach ($held as $category => [$seconds, $strikes, $kept]) {
            $all[$category] = [$now + min($seconds, self::MAX_SECONDS), $strikes, $now + min($kept, self::MAX_SECONDS)];
        }
        $this->save($all);
        $this->stored = true;
    }

    /**
     * @param list<string> $categories
     */
    public function clear(array $categories): void
    {
        if (!$this->stored) {
            return;
        }
        $all = array_diff_key($this->load(), array_flip($categories));
        $this->save($all);
        $this->stored = $all !== [];
    }

    /**
     * @return array<string, array{float, int, float}> category => [held until, strikes, the server's part held until]
     */
    private function load(): array
    {
        $raw = $this->apcu ? apcu_fetch($this->id) : json_decode((string) @file_get_contents($this->path()), true, 4);
        $out = [];
        foreach (\is_array($raw) ? $raw : [] as $category => $entry) {
            if (\is_string($category) && \is_array($entry) && is_numeric($entry[0] ?? null) && \is_int($entry[1] ?? null) && is_numeric($entry[2] ?? null)) {
                $out[$category] = [(float) $entry[0], $entry[1], (float) $entry[2]];
            }
        }

        return $out;
    }

    /**
     * @param array<string, array{float, int, float}> $all
     */
    private function save(array $all): void
    {
        if ($this->apcu) {
            $all === [] ? apcu_delete($this->id) : apcu_store($this->id, $all, self::MAX_SECONDS);

            return;
        }
        $path = $this->path();
        if ($all === []) {
            @unlink($path);

            return;
        }
        // Written beside it under a name nobody could have made a link at, and moved into place: a reader never sees half a file.
        $temporary = @is_dir(\dirname($path)) ? @tempnam(\dirname($path), 'tasalio-hold') : false;
        if ($temporary !== false && (@file_put_contents($temporary, json_encode($all)) === false || !@rename($temporary, $path))) {
            @unlink($temporary);
        }
    }

    private function path(): string
    {
        return rtrim($this->directory ?? sys_get_temp_dir(), '/\\').\DIRECTORY_SEPARATOR.$this->id.'.json';
    }
}
