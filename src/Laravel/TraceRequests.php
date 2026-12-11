<?php

declare(strict_types=1);

namespace Tasalio\Laravel;

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Tasalio\Client;

/**
 * The request's scope and span, from its first middleware. The service provider ends it after the
 * terminating callbacks and defer() have run.
 *
 * @internal
 */
final class TraceRequests
{
    public function __construct(private readonly Client $client)
    {
    }

    public function handle(Request $request, \Closure $next): mixed
    {
        $this->client->guard(function () use ($request): void {
            $ignored = array_filter((array) config('tasalio.ignore_paths', []), \is_string(...));
            if (config('tasalio.integrations.requests', true) === false || ($ignored !== [] && $request->is(...$ignored))) {
                $this->client->enterScope();

                return;
            }
            $this->client->startRequest([
                'method' => $request->getMethod(),
                'path' => '/'.ltrim($request->path(), '/'),
                'headers' => $request->headers->all(),
                'host' => $request->getHost(),
            ]);
        });

        return $next($request);
    }

    /** `/users/{id}`, or a Livewire update named by its component, whose name the request itself carries. */
    public static function route(Request $request, Route $route): string
    {
        $uri = '/'.ltrim($route->uri(), '/');
        if (str_ends_with($uri, '/livewire/update') || str_ends_with($uri, '-livewire/update')) {
            $snapshot = json_decode((string) $request->string('components.0.snapshot'), true);
            $name = \is_array($snapshot) && \is_array($snapshot['memo'] ?? null) ? ($snapshot['memo']['name'] ?? null) : null;
            if (\is_string($name) && preg_match('/^[A-Za-z0-9._:-]{1,100}$/', $name) === 1) {
                return 'livewire:'.$name;
            }
        }

        return $uri;
    }
}
