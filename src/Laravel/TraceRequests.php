<?php

declare(strict_types=1);

namespace Tasalio\Laravel;

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;
use Tasalio\Client;

/**
 * The request's scope and span, from its first middleware to after the response has been sent:
 * what was captured goes out in `terminate`, once the visitor has their page.
 */
final class TraceRequests
{
    public function __construct(private readonly Client $client)
    {
    }

    public function handle(Request $request, \Closure $next): mixed
    {
        $ignored = array_filter((array) config('tasalio.ignore_paths', []), \is_string(...));
        if ($ignored === [] || !$request->is(...$ignored)) {
            $this->client->startRequest([
                'method' => $request->getMethod(),
                'path' => '/'.ltrim($request->path(), '/'),
                'url' => $request->fullUrl(),
                'headers' => $request->headers->all(),
                'host' => $request->getHost(),
            ]);
        } else {
            $this->client->enterScope();
        }

        return $next($request);
    }

    /** Laravel makes a new instance for this: the client knows whether a request was started. */
    public function terminate(Request $request, Response $response): void
    {
        $this->client->endRequest($response->getStatusCode());
        $this->client->flush();
    }

    /** `/users/{id}`, or a Livewire update named by its component and method. */
    public static function route(Request $request, Route $route): string
    {
        $uri = '/'.ltrim($route->uri(), '/');
        if (str_ends_with($uri, '/livewire/update') || str_ends_with($uri, '-livewire/update')) {
            $snapshot = json_decode((string) $request->string('components.0.snapshot'), true);
            $name = \is_array($snapshot) && \is_array($snapshot['memo'] ?? null) ? ($snapshot['memo']['name'] ?? null) : null;
            $method = $request->string('components.0.calls.0.method')->toString();
            if (\is_string($name)) {
                return 'livewire:'.$name.($method === '' ? '' : '@'.$method);
            }
        }

        return $uri;
    }
}
