<?php

declare(strict_types=1);

namespace Tasalio\Symfony;

use Symfony\Component\HttpClient\AsyncDecoratorTrait;
use Symfony\Component\HttpClient\Response\AsyncContext;
use Symfony\Component\HttpClient\Response\AsyncResponse;
use Symfony\Contracts\HttpClient\ChunkInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\Service\ResetInterface;
use Tasalio\Client;
use Tasalio\Internal\Privacy;
use Tasalio\Span;

/**
 * Each request a span, and the trace and identity on those to `tracePropagationTargets`.
 *
 * @internal wired up by the bundle or the service provider
 */
final class TracingHttpClient implements HttpClientInterface, ResetInterface
{
    use AsyncDecoratorTrait;

    public function __construct(HttpClientInterface $client, private readonly Client $tasalio)
    {
        $this->client = $client;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $tasalio = $this->tasalio;
        $span = $tasalio->guard(static function () use ($tasalio, $method, $url, &$options): ?Span {
            $root = $tasalio->scope()->root();
            $span = $root !== null && $root->recording && !$root->isEnded() ? $tasalio->openSpan($method, ['kind' => Span::CLIENT, 'attributes' => [
                'http.request.method' => $method,
                'url.full' => Privacy::url($url),
                'server.address' => (string) parse_url($url, \PHP_URL_HOST),
            ]]) : null;
            $headers = $tasalio->outgoingHeaders($url, $span);
            if ($headers !== []) {
                $options['headers'] = array_replace(\is_array($options['headers'] ?? null) ? $options['headers'] : [], $headers);
            }

            return $span;
        });
        if ($span === null) {
            return $this->client->request($method, $url, $options);
        }

        return new AsyncResponse($this->client, $method, $url, $options, static function (ChunkInterface $chunk, AsyncContext $context) use ($span): \Generator {
            try {
                if ($chunk->isFirst()) {
                    $status = $context->getStatusCode();
                    $span->setAttribute('http.response.status_code', $status);
                    if ($status >= 500) {
                        $span->setError('HTTP '.$status);
                    }
                }
                if ($chunk->isLast()) {
                    $span->end();
                }
            } catch (\Throwable $error) {
                $span->setError($error->getMessage());
                $span->end();
                throw $error;
            }
            yield $chunk;
        });
    }
}
