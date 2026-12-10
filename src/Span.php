<?php

declare(strict_types=1);

namespace Tasalio;

use Tasalio\Internal\Ids;
use Tasalio\Internal\Input;
use Tasalio\Internal\Trace;

/**
 * One timed operation in a trace. Get one from {@see Client::startSpan()} (with a callback) or
 * {@see Client::openSpan()}, and end it once. A span that is not recorded (sampled out, over the
 * cap, traces off) still has ids, so what it propagates and what errors carry stays linked.
 *
 * Like the client, nothing here throws into your code.
 */
final class Span
{
    public const INTERNAL = 1;
    public const SERVER = 2;
    public const CLIENT = 3;
    public const PRODUCER = 4;
    public const CONSUMER = 5;

    /** @var array<string, mixed> */
    private array $attributes = [];
    private bool $error = false;
    private string $message = '';
    private ?float $end = null;
    private readonly int $began;

    /**
     * @internal spans are made by the client
     *
     * @param \Closure(self): void|null $onEnd
     */
    public function __construct(
        public readonly string $traceId,
        public readonly string $spanId,
        public readonly ?string $parentSpanId,
        private string $name,
        public readonly int $kind,
        public readonly bool $sampled,
        public readonly bool $recording,
        public readonly float $start,
        private readonly ?\Closure $onEnd = null,
    ) {
        // A start given in the past began that long ago.
        $this->began = hrtime(true) - (int) (max(0.0, microtime(true) - $start) * 1e9);
    }

    /** A span that records nothing: real ids, sent nowhere. */
    public static function none(): self
    {
        return new self(Trace::fresh()->id, Ids::spanId(), null, 'span', self::INTERNAL, false, false, microtime(true));
    }

    public function name(): string
    {
        return $this->name;
    }

    /**
     * @param string $name
     */
    public function setName(mixed $name): self
    {
        $text = Input::text($name);
        if ($text !== null && $text !== '') {
            $this->name = $text;
        }

        return $this;
    }

    /**
     * @param string                     $key
     * @param string|int|float|bool|null $value null removes it
     */
    public function setAttribute(mixed $key, mixed $value): self
    {
        $key = Input::text($key);
        if ($key !== null && $key !== '') {
            if ($value === null) {
                unset($this->attributes[$key]);
            } elseif (\is_scalar($value)) {
                $this->attributes[$key] = $value;
            }
        }

        return $this;
    }

    /**
     * @param array<string, string|int|float|bool|null> $attributes
     */
    public function setAttributes(mixed $attributes): self
    {
        foreach (Input::map($attributes) ?? [] as $key => $value) {
            if ($value === null || \is_scalar($value)) {
                $this->setAttribute($key, $value);
            }
        }

        return $this;
    }

    /** @return array<string, mixed> */
    public function attributes(): array
    {
        return $this->attributes;
    }

    /**
     * Status ERROR, with what went wrong.
     *
     * @param string $message
     */
    public function setError(mixed $message = ''): self
    {
        $this->error = true;
        $this->message = Input::text($message) ?? '';

        return $this;
    }

    public function isError(): bool
    {
        return $this->error;
    }

    public function errorMessage(): string
    {
        return $this->message;
    }

    public function isEnded(): bool
    {
        return $this->end !== null;
    }

    public function endTime(): ?float
    {
        return $this->end;
    }

    /**
     * Once; later calls do nothing.
     *
     * @param float|null $at unix seconds, when the operation ended earlier than now
     */
    public function end(mixed $at = null): void
    {
        if ($this->end !== null) {
            return;
        }
        // Measured on the monotonic clock: a wall clock that steps must not make a span negative or an hour long.
        $this->end = \is_float($at) || \is_int($at) ? max($this->start, (float) $at) : $this->start + (hrtime(true) - $this->began) / 1e9;
        if ($this->onEnd !== null) {
            try {
                ($this->onEnd)($this);
            } catch (\Throwable) {
                // The client guards its own work; this is the last line.
            }
        }
    }

    /** The W3C `traceparent` header naming this span as the parent. */
    public function traceparent(): string
    {
        return '00-'.$this->traceId.'-'.$this->spanId.'-'.($this->sampled ? '01' : '00');
    }
}
