<?php

declare(strict_types=1);

namespace Tasalio\Transport;

/**
 * The default transport: cURL over HTTP/1.1.
 *
 * - One deadline covers connecting, sending and reading the response, so a server that sends its
 *   headers and then stalls cannot hold a request past the bound. Connecting gets 2 s of it at most.
 * - Redirects are never followed. A 3xx comes back as it is, and the client stops sending.
 * - Only http and https, including for anything a server might redirect to.
 * - The handle is reused, so a worker that flushes after every job keeps its connection. A kept
 *   connection the server has since closed is retried once on a new one, within the deadline.
 * - On PHP 8.5 DNS, TLS sessions and connections persist across requests of one PHP-FPM worker.
 * - A child of `pcntl_fork()` opens its own connection and leaves the parent's socket alone.
 */
final class CurlTransport implements Transport
{
    private const CONNECT_TIMEOUT_MS = 2000;
    /** Errors of a kept connection the server closed: nothing came back, or the socket broke. */
    private const STALE = [52, 55, 56];
    /** The deadline passed, or the connection broke: a timeout or a reset. */
    private const INTERRUPTED = [28, ...self::STALE];

    private ?\CurlHandle $handle = null;
    /** A `CurlSharePersistentHandle` on PHP 8.5 */
    private ?object $share = null;
    private int $pid = 0;
    /**
     * @var list<\CurlHandle> a parent's handles, kept so the child never closes the parent's socket
     *
     * @phpstan-ignore property.onlyWritten
     */
    private array $inherited = [];

    /**
     * @param string|null $proxy    `http://user:pass@host:port`; unset, cURL reads `https_proxy` from the process
     * @param string|null $caBundle a PEM file of the CAs to trust, for a corporate CA
     */
    public function __construct(private readonly ?string $proxy = null, private readonly ?string $caBundle = null)
    {
    }

    public function send(string $url, array $headers, string $body, int $timeoutMs): Response
    {
        if ($url === '' || !\function_exists('curl_init')) {
            return Response::none();
        }
        $deadline = microtime(true) + max(1, $timeoutMs) / 1000;
        $handle = $this->handle();
        if ($handle === null) {
            return Response::none();
        }
        $response = $this->attempt($handle, $url, $headers, $body, $deadline, false);
        if ($response === null && \in_array(curl_errno($handle), self::STALE, true) && curl_getinfo($handle, \CURLINFO_NUM_CONNECTS) === 0 && microtime(true) < $deadline) {
            $response = $this->attempt($handle, $url, $headers, $body, $deadline, true);
        }

        return $response ?? Response::none(\in_array(curl_errno($handle), self::INTERRUPTED, true));
    }

    /**
     * @param non-empty-string      $url
     * @param array<string, string> $headers
     */
    private function attempt(\CurlHandle $handle, string $url, array $headers, string $body, float $deadline, bool $fresh): ?Response
    {
        curl_reset($handle);
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name.': '.$value;
        }
        // Without this, cURL sends "Expect: 100-continue" for larger bodies and waits for an answer.
        $lines[] = 'Expect:';

        $received = [];
        $timeoutMs = max(1, (int) (($deadline - microtime(true)) * 1000));
        $options = [
            \CURLOPT_URL => $url,
            \CURLOPT_POST => true,
            \CURLOPT_POSTFIELDS => $body,
            \CURLOPT_HTTPHEADER => $lines,
            \CURLOPT_RETURNTRANSFER => true,
            \CURLOPT_FOLLOWLOCATION => false,
            \CURLOPT_PROTOCOLS => \CURLPROTO_HTTP | \CURLPROTO_HTTPS,
            // HTTP/2 with compressed bodies broke on some cURL 8 builds, and long workers hit framing errors.
            \CURLOPT_HTTP_VERSION => \CURL_HTTP_VERSION_1_1,
            \CURLOPT_TIMEOUT_MS => $timeoutMs,
            \CURLOPT_CONNECTTIMEOUT_MS => min($timeoutMs, self::CONNECT_TIMEOUT_MS),
            \CURLOPT_FRESH_CONNECT => $fresh,
            // Millisecond timeouts below a second are ignored without this on resolvers that use signals.
            \CURLOPT_NOSIGNAL => true,
            \CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$received): int {
                $parts = explode(':', $line, 2);
                if (\count($parts) === 2) {
                    $received[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return \strlen($line);
            },
        ];
        if ($this->proxy !== null && $this->proxy !== '') {
            $options[\CURLOPT_PROXY] = $this->proxy;
        }
        if ($this->caBundle !== null && $this->caBundle !== '') {
            $options[\CURLOPT_CAINFO] = $this->caBundle;
        } elseif (\PHP_OS_FAMILY === 'Windows' && \defined('CURLSSLOPT_NATIVE_CA') && \ini_get('curl.cainfo') === '' && \ini_get('openssl.cafile') === '') {
            // PHP on Windows ships no CA bundle: trust the system's store instead of failing with error 60.
            $options[\CURLOPT_SSL_OPTIONS] = \CURLSSLOPT_NATIVE_CA;
        }
        curl_setopt_array($handle, $options);
        if ($this->share !== null) {
            curl_setopt($handle, \CURLOPT_SHARE, $this->share); // @phpstan-ignore argument.type (the persistent handle is PHP 8.5's)
        }

        $result = curl_exec($handle);
        if (!\is_string($result)) {
            return null;
        }

        /** @var array<string, string> $received */
        return new Response(curl_getinfo($handle, \CURLINFO_RESPONSE_CODE), $received, $result);
    }

    private function handle(): ?\CurlHandle
    {
        $pid = (int) getmypid();
        if ($this->handle !== null && $pid === $this->pid) {
            return $this->handle;
        }
        if ($this->handle !== null) {
            $this->inherited[] = $this->handle;
            $this->share = null;
        } else {
            $this->share = self::persistentShare();
        }
        $this->pid = $pid;
        $handle = curl_init();

        return $this->handle = $handle === false ? null : $handle;
    }

    private static function persistentShare(): ?object
    {
        if (!\function_exists('curl_share_init_persistent')) {
            return null;
        }
        try {
            $share = curl_share_init_persistent([\CURL_LOCK_DATA_DNS, \CURL_LOCK_DATA_SSL_SESSION, \CURL_LOCK_DATA_CONNECT]);

            return \is_object($share) ? $share : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
