<?php

declare(strict_types=1);

namespace Tasalio\Internal;

/**
 * One shutdown function for the whole process, flushing every live client that asked for it.
 *
 * This is the one static in the package, and it holds no data about anyone: a weak map from
 * client to the closure that flushes it. A client that is garbage collected drops out of it, so a
 * long-running worker that creates clients does not accumulate them.
 *
 * @internal
 */
final class Shutdown
{
    /** @var \WeakMap<object, \Closure(object): void>|null */
    private static ?\WeakMap $clients = null;

    private static bool $signals = false;

    /** Sends running now; a signal that arrives during one waits for it. */
    private static int $sending = 0;

    private static ?int $deferred = null;

    /** @var (\Closure(int): void)|null */
    private static ?\Closure $onSignal = null;

    /**
     * @param \Closure(object): void $flush   called with $client when the process shuts down
     * @param bool                   $signals also on SIGTERM and SIGINT, where the process can catch them
     */
    public static function register(object $client, \Closure $flush, bool $signals = false): void
    {
        if (self::$clients === null) {
            self::$clients = new \WeakMap();
            // Registered again from inside, so it runs after every other shutdown function, and after
            // the response has been handed to the visitor.
            register_shutdown_function(static fn () => register_shutdown_function(static function (): void {
                if (\function_exists('fastcgi_finish_request')) {
                    fastcgi_finish_request();
                }
                self::flush();
            }));
        }
        self::$clients[$client] = $flush;
        if ($signals && !self::$signals) {
            self::$signals = true;
            self::catchSignals();
        }
    }

    /**
     * Runs a send. A SIGTERM or SIGINT that arrives meanwhile is acted on once it returns: acted on
     * at once, its flush would find the send's records taken, and the process would end without them.
     *
     * @template T
     *
     * @param callable(): T $send
     *
     * @return T
     */
    public static function sending(callable $send): mixed
    {
        ++self::$sending;
        try {
            return $send();
        } finally {
            if (--self::$sending === 0 && self::$deferred !== null && self::$onSignal !== null) {
                $signal = self::$deferred;
                self::$deferred = null;
                (self::$onSignal)($signal);
            }
        }
    }

    private static function flush(): void
    {
        foreach (self::$clients ?? [] as $registered => $callback) {
            try {
                $callback($registered);
            } catch (\Throwable) {
                // The next client still gets its flush.
            }
        }
    }

    /**
     * A container is stopped with SIGTERM, and a signal's default action ends PHP without running
     * shutdown functions, so every deploy would lose the queue. Flush, then let the signal do what it
     * would have done. A signal the application handles or ignores is left to it.
     */
    private static function catchSignals(): void
    {
        if ((\PHP_SAPI !== 'cli' && \PHP_SAPI !== 'phpdbg') || !\function_exists('pcntl_signal') || !\function_exists('pcntl_signal_get_handler') || !\function_exists('pcntl_async_signals') || !\function_exists('posix_kill')) {
            return;
        }
        $handler = static function (int $signal) use (&$handler): void {
            if (self::$sending > 0) {
                self::$deferred = $signal;

                return;
            }
            self::flush();
            // A console framework installs its handler when a command starts and calls this one from it: the signal is the app's now.
            if (pcntl_signal_get_handler($signal) !== $handler) {
                return;
            }
            pcntl_signal($signal, \SIG_DFL);
            posix_kill((int) getmypid(), $signal);
        };
        self::$onSignal = $handler;
        foreach ([\SIGTERM, \SIGINT] as $signal) {
            if (pcntl_signal_get_handler($signal) === \SIG_DFL) {
                pcntl_async_signals(true);
                pcntl_signal($signal, $handler);
            }
        }
    }
}
