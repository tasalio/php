<?php

declare(strict_types=1);

namespace Tasalio\Tests\Support;

use Tasalio\Transport\Response;
use Tasalio\Transport\Transport;

/**
 * A stand-in for ingest: records every request, and answers from a script. Once the script runs
 * out, every request gets a 202 that accepted everything.
 */
final class RecordingTransport implements Transport
{
    /** @var list<array{url: string, path: string, headers: array<string, string>, body: array<string, mixed>, gzip: bool, raw: string}> */
    public array $requests = [];

    /** @var list<array{0: Response|\Throwable, 1: string|null, 2: int}> */
    private array $script = [];

    /** How long the answers served so far were held (`delayMs`). The wait is counted, not slept. */
    public int $waitedMs = 0;

    /**
     * @param array<string, string> $headers
     * @param string|null           $endpoint the path this answers, or null for whichever comes next
     */
    public function respond(int $status, mixed $body = null, array $headers = [], ?string $endpoint = null, int $delayMs = 0): void
    {
        $text = match (true) {
            $body === null => '',
            \is_string($body) => $body,
            default => json_encode($body, \JSON_THROW_ON_ERROR),
        };
        // A scripted status 0 is a request that timed out, as the fixtures mean it.
        $this->script[] = [new Response($status, array_change_key_case($headers, \CASE_LOWER), $text, $status === 0), $endpoint, $delayMs];
    }

    public function fail(\Throwable $error): void
    {
        $this->script[] = [$error, null, 0];
    }

    public function send(string $url, array $headers, string $body, int $timeoutMs): Response
    {
        $headers = array_change_key_case($headers, \CASE_LOWER);
        $gzip = ($headers['content-encoding'] ?? '') === 'gzip';
        $text = $gzip ? gzdecode($body) : $body;
        $json = ($headers['content-type'] ?? '') === 'application/json';
        $decoded = $json ? json_decode(\is_string($text) ? $text : '', true, 512, \JSON_THROW_ON_ERROR) : ['text' => $text];
        $path = parse_url($url, \PHP_URL_PATH);
        $path = \is_string($path) ? $path : '';

        $next = new Response(202, [], '{"received":1,"rejected":0,"errors":[]}');
        foreach ($this->script as $i => [$answer, $endpoint, $delayMs]) {
            if ($endpoint === null || str_ends_with($path, $endpoint)) {
                $next = $answer;
                $this->waitedMs += $delayMs;
                array_splice($this->script, $i, 1);
                break;
            }
        }
        if ($next instanceof \Throwable) {
            throw $next;
        }
        /** @var array<string, mixed> $decoded */
        $this->requests[] = ['url' => $url, 'path' => $path, 'headers' => $headers, 'body' => $decoded, 'gzip' => $gzip, 'raw' => \is_string($text) ? $text : ''];

        return $next;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function records(string $path, string $key): array
    {
        $out = [];
        foreach ($this->requests as $request) {
            if ($request['path'] !== $path || !\is_array($request['body'][$key] ?? null)) {
                continue;
            }
            foreach ($request['body'][$key] as $record) {
                if (\is_array($record)) {
                    /** @var array<string, mixed> $record */
                    $out[] = $record;
                }
            }
        }

        return $out;
    }

    /**
     * Every span sent to /v1/traces.
     *
     * @return list<array<string, mixed>>
     */
    public function spans(): array
    {
        return $this->otlp('/v1/traces', 'resourceSpans', 'scopeSpans', 'spans');
    }

    /**
     * Every record sent to /v1/logs.
     *
     * @return list<array<string, mixed>>
     */
    public function logs(): array
    {
        return $this->otlp('/v1/logs', 'resourceLogs', 'scopeLogs', 'logRecords');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function otlp(string $path, string $resources, string $scopes, string $records): array
    {
        $out = [];
        foreach ($this->records($path, $resources) as $resource) {
            foreach (\is_array($resource[$scopes] ?? null) ? $resource[$scopes] : [] as $scope) {
                $found = Wire::get($scope, $records);
                foreach (\is_array($found) ? $found : [] as $record) {
                    /** @var array<string, mixed> $record */
                    $out[] = $record;
                }
            }
        }

        return $out;
    }
}
