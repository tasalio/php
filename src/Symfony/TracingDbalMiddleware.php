<?php

declare(strict_types=1);

namespace Tasalio\Symfony;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Tasalio\Client;
use Tasalio\Internal\Sql;
use Tasalio\Span;

/**
 * Each DBAL 4 query a span, with its text and literals masked. Registered when DBAL 4 is installed.
 *
 * @internal
 */
final class TracingDbalMiddleware implements Middleware
{
    public function __construct(private readonly Client $client)
    {
    }

    /**
     * @internal
     *
     * @template T
     *
     * @param callable(): T $run
     *
     * @return T
     */
    public static function traced(Span $span, callable $run): mixed
    {
        try {
            return $run();
        } catch (\Throwable $error) {
            $span->setError($error->getMessage());
            throw $error;
        } finally {
            $span->end();
        }
    }

    /**
     * @internal a statement's span, only inside a recorded request, message or command, never a worker's polling between them
     *
     * @param array<array-key, mixed> $params the connection's
     *
     * @return \Closure(string): Span
     */
    public static function opener(Client $client, array $params): \Closure
    {
        $system = \is_string($params['driver'] ?? null) ? preg_replace('/^pdo_/', '', $params['driver']) : 'other_sql';

        return static fn (string $sql): Span => $client->guard(static function () use ($client, $system, $sql): Span {
            $root = $client->scope()->root();

            return $root !== null && $root->recording && !$root->isEnded() ? $client->openSpan(Sql::operation($sql), ['kind' => Span::CLIENT, 'attributes' => Sql::attributes((string) $system, $sql)]) : Span::none();
        }, Span::none());
    }

    public function wrap(Driver $driver): Driver
    {
        return new class($driver, $this->client) extends AbstractDriverMiddleware {
            public function __construct(Driver $driver, private readonly Client $client)
            {
                parent::__construct($driver);
            }

            public function connect(array $params): Connection
            {
                return new class(parent::connect($params), TracingDbalMiddleware::opener($this->client, $params)) extends AbstractConnectionMiddleware {
                    /** @param \Closure(string): Span $open */
                    public function __construct(Connection $connection, private readonly \Closure $open)
                    {
                        parent::__construct($connection);
                    }

                    public function prepare(string $sql): Statement
                    {
                        return new class(parent::prepare($sql), fn (): Span => ($this->open)($sql)) extends AbstractStatementMiddleware {
                            /** @param \Closure(): Span $open */
                            public function __construct(Statement $statement, private readonly \Closure $open)
                            {
                                parent::__construct($statement);
                            }

                            public function execute(): Result
                            {
                                return TracingDbalMiddleware::traced(($this->open)(), fn (): Result => parent::execute());
                            }
                        };
                    }

                    public function query(string $sql): Result
                    {
                        return TracingDbalMiddleware::traced(($this->open)($sql), fn (): Result => parent::query($sql));
                    }

                    public function exec(string $sql): int|string
                    {
                        return TracingDbalMiddleware::traced(($this->open)($sql), fn (): int|string => parent::exec($sql));
                    }
                };
            }
        };
    }
}
