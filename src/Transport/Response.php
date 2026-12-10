<?php

declare(strict_types=1);

namespace Tasalio\Transport;

/**
 * What ingest answered: the status (0 when nothing answered), the headers, and the raw body. With no
 * answer, `interrupted` says the request timed out or its connection was reset, which makes the next
 * request smaller; a host that refused the connection or could not be resolved is not that.
 */
final class Response
{
    /** @var array<string, string> lower-cased names */
    public readonly array $headers;

    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly int $status,
        array $headers = [],
        public readonly string $body = '',
        public readonly bool $interrupted = false,
    ) {
        $this->headers = array_change_key_case($headers, \CASE_LOWER);
    }

    public static function none(bool $interrupted = false): self
    {
        return new self(0, interrupted: $interrupted);
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}
