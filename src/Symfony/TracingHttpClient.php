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
use Tasalio\Span;

/** Each request a span, and the trace and identity on those to `tracePropagationTargets`. */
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
        if ($this->tasalio->scope()->root()?->isEnded() !== false) {
            return $this->client->request($method, $url, $options);
        }
        $span = $this->tasalio->openSpan($method, ['kind' => Span::CLIENT, 'attributes' => [
            'http.request.method' => $method,
            'url.full' => explode('?', explode('#', $url, 2)[0], 2)[0],
            'server.address' => (string) parse_url($url, \PHP_URL_HOST),
        ]]);
        $headers = $this->tasalio->outgoingHeaders($url, $span);
        if ($headers !== []) {
            $options['headers'] = array_replace(\is_array($options['headers'] ?? null) ? $options['headers'] : [], $headers);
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
