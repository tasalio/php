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
use Tasalio\Span;

/**
 * {@see TracingDbalMiddleware} for DBAL 3, whose statements may take their parameters in execute()
 * and whose exec() returns an int. Registered when DBAL 3 is installed.
 *
 * @internal
 */
final class TracingDbal3Middleware implements Middleware
{
    public function __construct(private readonly Client $client)
    {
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

                            /** @param mixed[]|null $params */
                            public function execute($params = null): Result
                            {
                                return TracingDbalMiddleware::traced(($this->open)(), fn (): Result => parent::execute($params));
                            }
                        };
                    }

                    public function query(string $sql): Result
                    {
                        return TracingDbalMiddleware::traced(($this->open)($sql), fn (): Result => parent::query($sql));
                    }

                    public function exec(string $sql): int
                    {
                        return TracingDbalMiddleware::traced(($this->open)($sql), fn (): int => parent::exec($sql));
                    }
                };
            }
        };
    }
}
