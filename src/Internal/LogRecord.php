<?php

declare(strict_types=1);

namespace Tasalio\Internal;

use Tasalio\Version;

/**
 * One log line as an OpenTelemetry LogRecord, in the OTLP/JSON encoding: 64-bit integers are
 * decimal strings, ids are lowercase hex, and every attribute is a typed value.
 *
 * Context goes through the {@see Normalizer} first, so a cycle or a huge value costs that value and
 * never the line. A record is built unredacted for `beforeSendLog` to see, and {@see finish()}
 * redacts and cuts whatever the hook returned; spans go through the same finish.
 *
 * The limits are `spec/contracts/limits.json` `otlp`.
 *
 * @internal
 */
final class LogRecord
{
    public const MAX_BODY_BYTES = 32_768;
    public const MAX_LONG_VALUE_BYTES = 16_384;
    public const MAX_VALUE_BYTES = 2048;
    public const MAX_ATTRIBUTES = 128;
    public const MAX_KEY_BYTES = 255;
    public const MAX_NAME_BYTES = 512;
    public const MAX_DEPTH = 16;
    public const LONG_VALUE_KEYS = ['exception.stacktrace', 'db.query.text', 'db.statement'];

    /** OTel's numbers for the spec's levels, and PSR-3's in between. */
    public const SEVERITY = ['trace' => 1, 'debug' => 5, 'info' => 9, 'notice' => 10, 'warn' => 13, 'warning' => 13, 'error' => 17, 'critical' => 18, 'alert' => 19, 'fatal' => 21, 'emergency' => 21];

    /** A record's own ids, though "session" is a sensitive word. */
    private const IDENTITY = ['user.id', 'device.id', 'session.id'];
    /** A span's URLs and paths, reduced whoever set them (spec section 19.5). */
    private const SPAN_URLS = ['url.full' => [Privacy::class, 'url'], 'http.url' => [Privacy::class, 'url'], 'url.path' => [Privacy::class, 'path'], 'http.target' => [Privacy::class, 'path']];
    private const MAX_STATUS_BYTES = 1024;
    private const MAX_NODES = 1000;
    private const MAX_PLACEHOLDERS = 128;
    private const MAX_CAUSES = 5;
    private const JSON = \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION | \JSON_INVALID_UTF8_SUBSTITUTE;

    private readonly Normalizer $normalizer;

    public function __construct(private readonly Redactor $redactor, int $maxDepth)
    {
        $this->normalizer = new Normalizer($redactor, self::MAX_LONG_VALUE_BYTES, $maxDepth, self::MAX_ATTRIBUTES, self::MAX_NODES);
    }

    /**
     * A span's attributes as a bounded copy, not yet redacted.
     *
     * @param array<array-key, mixed> $attributes
     *
     * @return array<string, mixed>
     */
    public function values(array $attributes): array
    {
        return $this->normalizer->normalize($attributes, null, true);
    }

    /**
     * A map logged as the message: its JSON, redacted, for the body.
     *
     * @param array<array-key, mixed> $map
     */
    public function json(array $map): string
    {
        return json_encode((object) $this->normalizer->normalize($map), self::JSON);
    }

    /**
     * What `beforeSendLog` or `beforeSendSpan` returned, redacted by key and by value and cut to the
     * limits: the body, a span's name and status, and every attribute at any depth.
     *
     * @param array<array-key, mixed> $record
     *
     * @return array<array-key, mixed>
     */
    public function finish(array $record, bool $span = false): array
    {
        if ($span && \is_array($record['attributes'] ?? null)) {
            foreach ($record['attributes'] as $i => $pair) {
                $reduce = \is_array($pair) && \is_string($pair['key'] ?? null) ? self::SPAN_URLS[$pair['key']] ?? null : null;
                if ($reduce !== null && \is_array($pair['value'] ?? null) && \is_string($pair['value']['stringValue'] ?? null)) {
                    $pair['value']['stringValue'] = $reduce($pair['value']['stringValue']);
                    $record['attributes'][$i] = $pair;
                }
            }
        }
        if (\is_array($record['body'] ?? null) && \is_string($record['body']['stringValue'] ?? null)) {
            $record['body']['stringValue'] = $this->redactor->text($record['body']['stringValue'], self::MAX_BODY_BYTES);
        }
        if (\is_string($record['name'] ?? null)) {
            $record['name'] = $this->redactor->text($record['name'], self::MAX_NAME_BYTES);
        }
        if (\is_array($record['status'] ?? null) && \is_string($record['status']['message'] ?? null)) {
            $record['status']['message'] = $this->redactor->text($record['status']['message'], self::MAX_STATUS_BYTES);
        }
        if (\is_array($record['attributes'] ?? null)) {
            $record['attributes'] = $this->pairs($record['attributes'], 1, self::IDENTITY);
        }

        return $record;
    }

    /**
     * @param array<array-key, mixed> $pairs
     * @param list<string>            $kept  keys never redacted by name
     *
     * @return array<array-key, mixed>
     */
    private function pairs(array $pairs, int $depth, array $kept = []): array
    {
        foreach ($pairs as $i => $pair) {
            if (!\is_array($pair) || !\is_string($pair['key'] ?? null) || !\is_array($pair['value'] ?? null)) {
                continue;
            }
            $key = $pair['key'];
            $pair['value'] = !\in_array($key, $kept, true) && $this->redactor->isSensitiveKey($key)
                ? ['stringValue' => Redactor::MASK]
                : $this->finishValue($pair['value'], \in_array($key, self::LONG_VALUE_KEYS, true) ? self::MAX_LONG_VALUE_BYTES : self::MAX_VALUE_BYTES, $depth);
            $pairs[$i] = $pair;
        }

        return $pairs;
    }

    /**
     * @param array<array-key, mixed> $value
     *
     * @return array<array-key, mixed>
     */
    private function finishValue(array $value, int $maxBytes, int $depth): array
    {
        if (\is_string($value['stringValue'] ?? null)) {
            $value['stringValue'] = $this->redactor->text($value['stringValue'], $maxBytes);
        } elseif ($depth >= self::MAX_DEPTH) {
            return ['stringValue' => '[Object]'];
        } elseif (\is_array($value['arrayValue'] ?? null) && \is_array($value['arrayValue']['values'] ?? null)) {
            $value['arrayValue']['values'] = array_map(fn (mixed $item): mixed => \is_array($item) ? $this->finishValue($item, self::MAX_VALUE_BYTES, $depth + 1) : $item, $value['arrayValue']['values']);
        } elseif (\is_array($value['kvlistValue'] ?? null) && \is_array($value['kvlistValue']['values'] ?? null)) {
            $value['kvlistValue']['values'] = $this->pairs($value['kvlistValue']['values'], $depth + 1);
        }

        return $value;
    }

    /**
     * @param key-of<self::SEVERITY>                                         $level
     * @param array<string, mixed>                                           $context
     * @param array<string, string>                                          $identity
     * @param array{trace_id: string, span_id: string|null, flags: int|null} $trace
     *
     * @return array<string, mixed>
     */
    public function build(string $level, string $message, array $context, array $identity, array $trace, ?\DateTimeInterface $time): array
    {
        $attributes = $identity;
        $exception = $context['exception'] ?? null;
        if ($exception instanceof \Throwable) {
            unset($context['exception']);
            $attributes += self::exception($exception);
        }

        $dropped = 0;
        $values = $this->normalizer->normalize($context, static function (string $key, string $reason) use (&$dropped): void {
            $dropped += $reason === 'too_many_properties' ? 1 : 0;
        }, true);
        $list = [];
        foreach ($attributes + $values as $key => $value) {
            $key = Bytes::utf8(Bytes::truncate((string) $key, self::MAX_KEY_BYTES));
            if ($key === '' || $value === null) {
                continue;
            }
            if (\count($list) >= self::MAX_ATTRIBUTES) {
                ++$dropped;
                continue;
            }
            $list[] = ['key' => $key, 'value' => self::attribute($value)];
        }

        $observed = self::now();
        $record = [
            'timeUnixNano' => self::nanos($time) ?? $observed,
            'observedTimeUnixNano' => $observed,
            'severityNumber' => self::SEVERITY[$level],
            'severityText' => $level,
            'body' => ['stringValue' => Bytes::truncate($this->interpolate($message, $attributes, $values), self::MAX_BODY_BYTES + Redactor::SLACK_BYTES)],
            'attributes' => $list,
        ];
        if ($dropped > 0) {
            $record['droppedAttributesCount'] = $dropped;
        }
        $record['traceId'] = $trace['trace_id'];
        if ($trace['span_id'] !== null) {
            $record['spanId'] = $trace['span_id'];
        }
        if ($trace['flags'] !== null) {
            $record['flags'] = $trace['flags'];
        }

        return $record;
    }

    /** The resource every log record and span of one client belongs to, as JSON. */
    public static function resource(Options $o): string
    {
        $attributes = [];
        foreach ([
            'service.name' => $o->service,
            'service.version' => $o->release,
            'deployment.environment.name' => $o->environment,
            'host.name' => $o->serverName,
            'process.pid' => (int) getmypid(),
            'process.runtime.version' => \PHP_VERSION,
            'telemetry.sdk.name' => Version::LIB,
            'telemetry.sdk.language' => 'php',
            'telemetry.sdk.version' => Version::VERSION,
        ] as $key => $value) {
            if ($value !== '') {
                $attributes[] = ['key' => $key, 'value' => self::value($value)];
            }
        }

        return json_encode(['attributes' => $attributes], self::JSON);
    }

    /**
     * @param array<string, string>   $attributes
     * @param array<array-key, mixed> $values
     */
    private function interpolate(string $message, array $attributes, array $values): string
    {
        $message = Bytes::truncate($message, self::MAX_BODY_BYTES * 2);
        if (!str_contains($message, '{')) {
            return $message;
        }
        $filled = preg_replace_callback('/\{([A-Za-z0-9_.]{1,64})\}/', function (array $match) use ($attributes, $values): string {
            if (\array_key_exists($match[1], $values) && $this->redactor->isSensitiveKey($match[1])) {
                return Redactor::MASK;
            }
            $value = $match[1] === 'exception' ? ($attributes['exception.message'] ?? $values['exception'] ?? $match[0]) : ($values[$match[1]] ?? $match[0]);

            return match (true) {
                \is_bool($value) => $value ? 'true' : 'false',
                \is_scalar($value) => (string) $value,
                default => $match[0],
            };
        }, $message, self::MAX_PLACEHOLDERS);

        return $filled ?? $message;
    }

    /**
     * @return array<string, string>
     */
    private static function exception(\Throwable $error): array
    {
        return [
            'exception.type' => self::type($error),
            'exception.message' => Bytes::truncate($error->getMessage(), self::MAX_VALUE_BYTES + Redactor::SLACK_BYTES),
            'exception.stacktrace' => self::stacktrace($error),
        ];
    }

    /** Causes included, arguments never: PHP's own trace text prints the start of every string argument. */
    private static function stacktrace(\Throwable $error): string
    {
        $text = '';
        for ($i = 0, $current = $error; $current !== null && $i < self::MAX_CAUSES; $current = $current->getPrevious(), ++$i) {
            $text .= ($i > 0 ? "\nCaused by: " : '').self::type($current).': '.Bytes::truncate($current->getMessage(), self::MAX_VALUE_BYTES).' in '.$current->getFile().':'.$current->getLine();
            foreach ($current->getTrace() as $n => $call) {
                if (\strlen($text) > self::MAX_LONG_VALUE_BYTES) {
                    break 2;
                }
                $at = isset($call['file']) ? $call['file'].'('.($call['line'] ?? 0).')' : '[internal function]';
                $text .= "\n#{$n} {$at}: ".($call['class'] ?? '').($call['type'] ?? '').$call['function'].'()';
            }
        }

        return Bytes::truncate($text, self::MAX_LONG_VALUE_BYTES + Redactor::SLACK_BYTES);
    }

    /** An anonymous class's name carries a NUL byte and the path it was declared at. */
    private static function type(\Throwable $error): string
    {
        return explode("\0", $error::class, 2)[0];
    }

    /**
     * A typed value, unredacted and cut with room to spare: finish() cuts it to its limit.
     *
     * @return array<string, mixed>|\stdClass
     */
    public static function attribute(mixed $value): array|\stdClass
    {
        if (\is_array($value)) {
            $json = json_encode($value, self::JSON);
            if (\strlen($json) > self::MAX_VALUE_BYTES) {
                return ['stringValue' => Bytes::truncate($json, self::MAX_VALUE_BYTES + Redactor::SLACK_BYTES)];
            }
        }

        return self::value($value);
    }

    /**
     * @return array<string, mixed>|\stdClass
     */
    private static function value(mixed $value): array|\stdClass
    {
        if (\is_array($value)) {
            if (array_is_list($value)) {
                return ['arrayValue' => ['values' => array_map(self::value(...), $value)]];
            }
            $pairs = [];
            foreach ($value as $key => $item) {
                $pairs[] = ['key' => (string) $key, 'value' => self::value($item)];
            }

            return ['kvlistValue' => ['values' => $pairs]];
        }

        return match (true) {
            \is_string($value) => ['stringValue' => Bytes::truncate($value, self::MAX_LONG_VALUE_BYTES + Redactor::SLACK_BYTES)],
            \is_int($value) => ['intValue' => (string) $value],
            \is_bool($value) => ['boolValue' => $value],
            \is_float($value) => ['doubleValue' => $value],
            default => new \stdClass(),
        };
    }

    private static function now(): string
    {
        [$fraction, $seconds] = explode(' ', microtime());

        return $seconds.substr($fraction, 2, 6).'000';
    }

    /** Unix seconds as OTLP's decimal nanoseconds. */
    public static function fromSeconds(float $seconds): string
    {
        return \sprintf('%.0f', round($seconds * 1_000_000)).'000';
    }

    private static function nanos(?\DateTimeInterface $time): ?string
    {
        $nanos = $time === null ? '' : ltrim($time->format('Uu').'000', '0');

        return preg_match('/^\d+$/', $nanos) === 1 ? $nanos : null;
    }
}
