<?php

declare(strict_types=1);

namespace Tasalio\Internal;

use Tasalio\Scope;
use Tasalio\Span;

/**
 * Where one client's current scope lives. Every client has its own, so a scope entered through one
 * client is invisible to another.
 *
 * A stack per execution context: the main program, each running Fiber, and each Swoole or OpenSwoole
 * coroutine. Work run inside a Fiber (ReactPHP, Amp, Revolt) or a coroutine (Octane on Swoole) keeps
 * its scopes while others run, and one that has not entered a scope of its own starts from the
 * client's root scope, never from whichever ran last. A coroutine's scopes are kept by its context
 * object, so they go when it ends. Nothing is kept in a static, so nothing survives the client.
 *
 * A unit of work started inside another (a sync job in a request, `Artisan::call` in a job) nests:
 * the outer scope is current again once the inner unit's root span ends. Once an outermost unit's
 * root span ends, a fresh scope is current until the next unit starts.
 *
 * @internal
 */
final class ScopeStore
{
    /** A unit that never ends must not let the scopes it nested in pile up in a long-running worker. */
    private const MAX_NESTED = 16;

    /** @var \WeakMap<object, array{entered: Scope|null, stack: list<Scope>, outer: list<Scope>}> keyed by Fiber or coroutine context */
    private \WeakMap $contexts;

    /** @var array{entered: Scope|null, stack: list<Scope>, outer: list<Scope>} */
    private array $main = ['entered' => null, 'stack' => [], 'outer' => []];

    /** @var (\Closure(): ?object)|null the running coroutine's context, null outside one */
    private readonly ?\Closure $coroutine;

    public function __construct(private readonly Scope $root)
    {
        $this->contexts = new \WeakMap();
        $coroutine = null;
        foreach (['Swoole\\Coroutine', 'OpenSwoole\\Coroutine'] as $class) {
            if (class_exists($class, false)) {
                $coroutine = static function () use ($class): ?object {
                    $context = $class::getCid() > 0 ? $class::getContext() : null;

                    return \is_object($context) ? $context : null;
                };
                break;
            }
        }
        $this->coroutine = $coroutine;
    }

    public function current(): Scope
    {
        $state = $this->load();
        if ($state['stack'] !== []) {
            return $state['stack'][\count($state['stack']) - 1];
        }

        return $state['entered'] ?? $this->root;
    }

    /**
     * Run $work with $scope current, and put the previous scope back however it ends.
     *
     * @template T
     *
     * @param callable(Scope): T $work
     *
     * @return T
     */
    public function run(Scope $scope, callable $work): mixed
    {
        $state = $this->load();
        $state['stack'][] = $scope;
        $depth = \count($state['stack']);
        $this->save($state);
        try {
            return $work($scope);
        } finally {
            $state = $this->load();
            $state['stack'] = \array_slice($state['stack'], 0, $depth - 1);
            $this->save($state);
        }
    }

    /**
     * Make $scope current for the rest of the enclosing run(), or of this context when there is none.
     * Nested, the scope it replaces comes back when leave() is given $scope's root span.
     */
    public function enter(Scope $scope, bool $nested = false): void
    {
        $state = $this->load();
        // Past the cap the outermost go, so each leave() still gives back the scope its own unit replaced.
        $state['outer'] = $nested ? \array_slice([...$state['outer'], $this->current()], -self::MAX_NESTED) : [];
        $this->replace($state, $scope);
    }

    /**
     * A unit of work whose root span ended: the scope a nested one was started from is current again,
     * and after any other comes a fresh one, so nothing the unit set reaches the work after it.
     */
    public function leave(Span $root): void
    {
        if ($this->current()->root() !== $root) {
            return;
        }
        $state = $this->load();
        $outer = array_pop($state['outer']);
        $this->replace($state, $outer ?? $this->root->detached());
    }

    /**
     * @param array{entered: Scope|null, stack: list<Scope>, outer: list<Scope>} $state
     */
    private function replace(array $state, Scope $scope): void
    {
        if ($state['stack'] !== []) {
            $state['stack'][\count($state['stack']) - 1] = $scope;
        } else {
            $state['entered'] = $scope;
        }
        $this->save($state);
    }

    /**
     * @return array{entered: Scope|null, stack: list<Scope>, outer: list<Scope>}
     */
    private function load(): array
    {
        $context = $this->context();
        if ($context === null) {
            return $this->main;
        }

        return $this->contexts[$context] ?? ['entered' => null, 'stack' => [], 'outer' => []];
    }

    /**
     * @param array{entered: Scope|null, stack: list<Scope>, outer: list<Scope>} $state
     */
    private function save(array $state): void
    {
        $context = $this->context();
        if ($context === null) {
            $this->main = $state;
        } elseif ($state['entered'] === null && $state['stack'] === [] && $state['outer'] === []) {
            unset($this->contexts[$context]);
        } else {
            $this->contexts[$context] = $state;
        }
    }

    /** The running coroutine's context, else the running Fiber, else null for the main program. */
    private function context(): ?object
    {
        return ($this->coroutine !== null ? ($this->coroutine)() : null) ?? \Fiber::getCurrent();
    }
}
