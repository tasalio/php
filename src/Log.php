<?php

declare(strict_types=1);

namespace Tasalio;

/**
 * The built-in logger: `$tasalio->logger()->info('cart loaded', ['items' => 3])`. Each line goes
 * through {@see Client::log()}. For Monolog, use {@see Monolog\TasalioHandler}.
 */
final class Log
{
    public function __construct(private readonly Client $client)
    {
    }

    /**
     * @param string|\Stringable   $message
     * @param array<string, mixed> $attributes
     */
    public function trace(mixed $message, mixed $attributes = []): void
    {
        $this->client->log('trace', $message, $attributes);
    }

    /**
     * @param string|\Stringable   $message
     * @param array<string, mixed> $attributes
     */
    public function debug(mixed $message, mixed $attributes = []): void
    {
        $this->client->log('debug', $message, $attributes);
    }

    /**
     * @param string|\Stringable   $message
     * @param array<string, mixed> $attributes
     */
    public function info(mixed $message, mixed $attributes = []): void
    {
        $this->client->log('info', $message, $attributes);
    }

    /**
     * @param string|\Stringable   $message
     * @param array<string, mixed> $attributes
     */
    public function warn(mixed $message, mixed $attributes = []): void
    {
        $this->client->log('warn', $message, $attributes);
    }

    /**
     * @param string|\Stringable   $message
     * @param array<string, mixed> $attributes
     */
    public function warning(mixed $message, mixed $attributes = []): void
    {
        $this->client->log('warning', $message, $attributes);
    }

    /**
     * @param string|\Stringable   $message
     * @param array<string, mixed> $attributes an exception under `exception` is captured as an error too
     */
    public function error(mixed $message, mixed $attributes = []): void
    {
        $this->client->log('error', $message, $attributes);
    }

    /**
     * @param string|\Stringable   $message
     * @param array<string, mixed> $attributes
     */
    public function fatal(mixed $message, mixed $attributes = []): void
    {
        $this->client->log('fatal', $message, $attributes);
    }
}
