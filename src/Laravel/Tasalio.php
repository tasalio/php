<?php

declare(strict_types=1);

namespace Tasalio\Laravel;

use Illuminate\Support\Facades\Facade;
use Tasalio\Client;

/**
 * `Tasalio::track('order_created', ['total' => 42])`, and every other method of {@see Client}.
 *
 * @mixin Client
 */
final class Tasalio extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return Client::class;
    }
}
