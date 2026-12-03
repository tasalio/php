<?php

declare(strict_types=1);

namespace Tasalio\Internal;

/**
 * The ids of the OpenTelemetry span that is active right now, when the application runs
 * OpenTelemetry. It is never autoloaded: a tracer that is in use is already loaded.
 *
 * @internal
 */
final class TraceContext
{
    /**
     * @return array{trace_id: string, span_id: string, flags: int|null}|null
     */
    public static function openTelemetry(): ?array
    {
        if (!class_exists(\OpenTelemetry\API\Trace\Span::class, false)) {
            return null;
        }
        // OpenTelemetry raises a warning when its context is read in a Fiber it does not know.
        $silence = \Fiber::getCurrent() !== null;
        if ($silence) {
            set_error_handler(static fn (): bool => true);
        }
        try {
            $context = \OpenTelemetry\API\Trace\Span::getCurrent()->getContext();

            return $context->isValid() ? ['trace_id' => $context->getTraceId(), 'span_id' => $context->getSpanId(), 'flags' => $context->getTraceFlags() & 0xFF] : null;
        } catch (\Throwable) {
            return null;
        } finally {
            if ($silence) {
                restore_error_handler();
            }
        }
    }
}
