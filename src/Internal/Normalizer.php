<?php

declare(strict_types=1);

namespace Tasalio\Internal;

/**
 * The one normaliser, for event payloads, event context, error context, breadcrumb data and tags
 * alike, so a limit configured once applies everywhere.
 *
 * Everything here is about not losing the event. The server refuses an oversize string rather
 * than truncating it, and refuses the whole event for one bad value, so trimming locally is the
 * difference between a slightly shorter field and no data at all. What comes out is always
 * JSON-encodable: no resources, no NAN or INF, no cycles.
 *
 * It never runs the app's code. `jsonSerialize()`, `__toString()`, property hooks and lazy
 * objects can query a database or throw, so an object that is not a plain `stdClass` or a known
 * value (dates, enums, throwables) is sent as its class name. The walk is bounded by the depth the
 * server accepts and a budget of nodes for one call.
 *
 * @internal
 */
final class Normalizer
{
    /** Nested values visited in one normalize() call. An event the server accepts has far fewer. */
    private const MAX_NODES = 10_000;

    private readonly Redactor $redactor;
    /** Before a `before*` hook: nothing redacted yet, and strings cut with room for the redaction that follows it. */
    private bool $raw = false;

    /**
     * @param int $maxNodes nested values visited in one normalize() call
     */
    public function __construct(
        ?Redactor $redactor = null,
        private readonly int $maxStringBytes = Limits::MAX_STRING_BYTES,
        private readonly int $maxDepth = Limits::MAX_DEPTH,
        private readonly int $maxProperties = Limits::MAX_PROPERTIES_PER_EVENT,
        private readonly int $maxNodes = self::MAX_NODES,
    ) {
        $this->redactor = $redactor ?? new Redactor();
    }

    /**
     * @param array<array-key, mixed>                                                  $props
     * @param (callable(string, 'too_many_properties'|'truncated'|'depth'): void)|null $onDrop called for everything trimmed or discarded
     * @param bool                                                                     $raw    for a `before*` hook to see: the same bounded copy, not yet redacted
     *
     * @return array<string, mixed>
     */
    public function normalize(array $props, ?callable $onDrop = null, bool $raw = false): array
    {
        $this->raw = $raw;
        $out = [];
        $count = 0;
        $budget = $this->maxNodes;
        foreach ($props as $key => $value) {
            $key = (string) $key;
            if ($count >= $this->maxProperties) {
                if ($onDrop !== null) {
                    $onDrop($key, 'too_many_properties');
                }
                continue;
            }
            $out[$key] = $this->visit($key, $value, 1, new \SplObjectStorage(), $onDrop, $budget);
            ++$count;
        }

        return $out;
    }

    /**
     * @param \SplObjectStorage<object, mixed> $path   the objects on the way down to this value, for cycles
     * @param int                              $budget nodes left for this normalize() call
     */
    private function visit(string $key, mixed $value, int $depth, \SplObjectStorage $path, ?callable $onDrop, int &$budget): mixed
    {
        if (!$this->raw && $this->redactor->isSensitiveKey($key)) {
            return Redactor::MASK;
        }
        if (\is_string($value)) {
            return $this->text($key, $value, $onDrop);
        }
        if (\is_float($value)) {
            // NAN and INF are not JSON and would make the whole request body unencodable.
            return is_finite($value) ? $value : null;
        }
        if ($value === null || \is_int($value) || \is_bool($value)) {
            return $value;
        }
        if (\is_array($value)) {
            // The server counts payload and context themselves as depth 1, so a value that would land
            // at depth 4 is refused. Collapse it rather than lose the event, and say so. This is also
            // what ends an array that holds itself by reference.
            if ($depth >= $this->maxDepth) {
                if ($onDrop !== null) {
                    $onDrop($key, 'depth');
                }

                return (array_is_list($value) ? '[Array(' : '[Object(').\count($value).')]';
            }

            return $this->children($key, $value, $depth, $path, $onDrop, $budget);
        }
        if (!\is_object($value)) {
            return '[Resource]';
        }

        return $this->object($key, $value, $depth, $path, $onDrop, $budget);
    }

    /**
     * @param \SplObjectStorage<object, mixed> $path
     */
    private function object(string $key, object $value, int $depth, \SplObjectStorage $path, ?callable $onDrop, int &$budget): mixed
    {
        if ($value::class === 'CurlHandle') {
            return '[Resource]';
        }
        if ($value instanceof \Closure) {
            return '[Function]';
        }
        if ($value instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($value)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
        }
        if ($value instanceof \BackedEnum) {
            return $value->value;
        }
        if ($value instanceof \UnitEnum) {
            return $value->name;
        }
        if ($value instanceof \Throwable) {
            return ['name' => $value::class, 'message' => $this->text($key, ExceptionBuilder::message($value), null)];
        }
        if ($value::class !== \stdClass::class) {
            return get_debug_type($value);
        }
        if ($path->offsetExists($value)) {
            return '[Circular]';
        }

        $vars = get_object_vars($value);
        if ($depth >= $this->maxDepth) {
            if ($onDrop !== null) {
                $onDrop($key, 'depth');
            }

            return '[Object('.\count($vars).')]';
        }
        $path->offsetSet($value, null);
        try {
            return $this->children($key, $vars, $depth, $path, $onDrop, $budget);
        } finally {
            $path->offsetUnset($value);
        }
    }

    /**
     * @param array<array-key, mixed>          $values
     * @param \SplObjectStorage<object, mixed> $path
     *
     * @return array<array-key, mixed>
     */
    private function children(string $key, array $values, int $depth, \SplObjectStorage $path, ?callable $onDrop, int &$budget): array
    {
        $list = array_is_list($values);
        $out = [];
        foreach ($values as $childKey => $child) {
            if (--$budget < 0) {
                // Out of nodes: the rest of this container is left out, and said so.
                if ($onDrop !== null) {
                    $onDrop($key, 'truncated');
                }
                break;
            }
            $label = $list ? $key.'['.$childKey.']' : (string) $childKey;
            $out[$childKey] = $this->visit($label, $child, $depth + 1, $path, $onDrop, $budget);
        }

        return $out;
    }

    /**
     * A flat map already validated, such as traits: redacted by key and by value, otherwise as it was.
     *
     * @param array<string, mixed> $map
     *
     * @return array<string, mixed>
     */
    public function redact(array $map): array
    {
        foreach ($map as $key => $value) {
            if ($this->redactor->isSensitiveKey($key)) {
                $map[$key] = Redactor::MASK;
            } elseif (\is_string($value)) {
                $map[$key] = $this->redactor->value($value);
            }
        }

        return $map;
    }

    /** A string that is sent on its own: a message, a name, a line of output. */
    public function string(string $value, int $maxBytes): string
    {
        return $this->redactor->text($value, $maxBytes);
    }

    public function isSensitiveKey(string $key): bool
    {
        return $this->redactor->isSensitiveKey($key);
    }

    private function text(string $key, string $value, ?callable $onDrop): string
    {
        if ($this->raw) {
            return Bytes::truncate($value, $this->maxStringBytes + Redactor::SLACK_BYTES);
        }
        $text = $this->redactor->wide($value, $this->maxStringBytes);
        if (\strlen($text) <= $this->maxStringBytes) {
            return $text;
        }
        if ($onDrop !== null) {
            $onDrop($key, 'truncated');
        }

        return Bytes::truncate($text, $this->maxStringBytes);
    }

    /**
     * The server counts an event's payload keys and context keys together against one cap and refuses
     * the whole event over it. Context is the SDK's own and comes first; payload keys past the room
     * that is left are dropped here, each one reported.
     *
     * @param array<string, mixed>          $payload
     * @param array<string, mixed>          $context
     * @param (callable(string): void)|null $onDrop
     *
     * @return array<string, mixed>
     */
    public static function capCombined(array $payload, array $context, int $max = Limits::MAX_PROPERTIES_PER_EVENT, ?callable $onDrop = null): array
    {
        $room = max(0, $max - \count($context));
        if (\count($payload) <= $room) {
            return $payload;
        }
        $out = [];
        $index = 0;
        foreach ($payload as $key => $value) {
            if ($index < $room) {
                $out[$key] = $value;
            } elseif ($onDrop !== null) {
                $onDrop($key);
            }
            ++$index;
        }

        return $out;
    }

    /**
     * Tags are their own shape: flat, string-valued, and capped tighter than properties.
     *
     * @param array<array-key, mixed>       $tags
     * @param (callable(string): void)|null $onDrop
     * @param bool                          $raw    as for normalize()
     *
     * @return array<string, string>
     */
    public function tags(array $tags, ?callable $onDrop = null, bool $raw = false): array
    {
        $out = [];
        $count = 0;
        foreach ($tags as $key => $value) {
            $key = (string) $key;
            if ($count >= Limits::MAX_TAGS) {
                if ($onDrop !== null) {
                    $onDrop($key);
                }
                continue;
            }
            $text = Input::tagValue($value);
            if ($text === null) {
                continue;
            }
            $out[Bytes::truncate($key, Limits::MAX_TAG_KEY_BYTES)] = match (true) {
                $raw => Bytes::truncate($text, Limits::MAX_TAG_VALUE_BYTES + Redactor::SLACK_BYTES),
                $this->redactor->isSensitiveKey($key) => Redactor::MASK,
                default => $this->redactor->text($text, Limits::MAX_TAG_VALUE_BYTES),
            };
            ++$count;
        }

        return $out;
    }
}
