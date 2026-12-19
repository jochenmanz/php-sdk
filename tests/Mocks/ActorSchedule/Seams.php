<?php

declare(strict_types=1);

namespace Dapr\Mocks\ActorSchedule;

use Closure;
use Fiber;
use Throwable;

/**
 * Controlled suspension and fault-injection registry for deterministic Fiber scheduling.
 */
final class Seams
{
    public const string FACTORY_MAKE = 'factory.make';
    public const string CACHE_CONSTRUCT = 'cache.construct';
    public const string CACHE_GET = 'cache.get';
    public const string CACHE_SET = 'cache.set';
    public const string CACHE_EVICT = 'cache.evict';
    public const string CACHE_RESET = 'cache.reset';
    public const string CACHE_FLUSH = 'cache.flush';
    public const string CACHE_CLEAR_ACTOR = 'cache.clearActor';
    public const string ACTOR_ON_ACTIVATION = 'actor.onActivation';
    public const string ACTOR_ON_DEACTIVATION = 'actor.onDeactivation';
    public const string ACTOR_GET_ID = 'actor.getId';
    public const string ACTOR_GET_TYPE = 'actor.getType';
    public const string TRANSPORT_COMMIT = 'transport.commit';
    public const string TRANSPORT_GET_STATE = 'transport.getState';
    public const string TRANSPORT_REQUEST = 'transport.request';
    public const string LOGGER_LOG = 'logger.log';
    public const string LOAN = 'loan';

    private bool $suspendAll = false;

    private bool $paused = false;

    private int $sequence = 0;

    /** @var array<string, true> */
    private array $suspendPoints = [];

    /** @var array<string, list<?Closure>> */
    private array $suspendOnce = [];

    /** @var array<string, list<Closure>> */
    private array $suspendPredicates = [];

    /** @var array<string, list<array{error: Throwable, when: ?Closure}>> */
    private array $failOnce = [];

    /** @var array<string, list<Closure>> */
    private array $beforeHooks = [];

    /** @var array<string, list<Closure>> */
    private array $afterHooks = [];

    /** @var list<array{seq: int, point: string, fiber: string, context: array<string, mixed>, suspended: bool}> */
    private array $hits = [];

    public function suspendAt(string ...$points): self
    {
        foreach ($points as $point) {
            $this->suspendPoints[$point] = true;
        }

        return $this;
    }

    public function suspendAll(): self
    {
        $this->suspendAll = true;

        return $this;
    }

    /**
     * Suspend the next matching hit at `$point` once.
     *
     * @param ?Closure(array<string, mixed>): bool $when
     */
    public function suspendOnce(string $point, ?Closure $when = null): self
    {
        $this->suspendOnce[$point][] = $when;

        return $this;
    }

    /**
     * Suspend whenever `$predicate($context)` returns true at `$point`.
     *
     * @param Closure(array<string, mixed>): bool $predicate
     */
    public function suspendWhen(string $point, Closure $predicate): self
    {
        $this->suspendPredicates[$point][] = $predicate;

        return $this;
    }

    public function clearSuspensions(): self
    {
        $this->suspendAll = false;
        $this->suspendPoints = [];
        $this->suspendOnce = [];
        $this->suspendPredicates = [];

        return $this;
    }

    /**
     * Throw `$error` on the next matching hit at `$point` (after any suspension resumes).
     *
     * @param ?Closure(array<string, mixed>): bool $when
     */
    public function failOnce(string $point, Throwable $error, ?Closure $when = null): self
    {
        $this->failOnce[$point][] = ['error' => $error, 'when' => $when];

        return $this;
    }

    public function clearFaults(): self
    {
        $this->failOnce = [];

        return $this;
    }

    /**
     * Run `$callback($context, $this)` before suspension at `$point`.
     *
     * @param Closure(array<string, mixed>, self): void $callback
     */
    public function before(string $point, Closure $callback): self
    {
        $this->beforeHooks[$point][] = $callback;

        return $this;
    }

    /**
     * Run `$callback($context, $this)` after any suspension resumes at `$point`.
     *
     * @param Closure(array<string, mixed>, self): void $callback
     */
    public function after(string $point, Closure $callback): self
    {
        $this->afterHooks[$point][] = $callback;

        return $this;
    }

    public function pause(): void
    {
        $this->paused = true;
    }

    public function unpause(): void
    {
        $this->paused = false;
    }

    /**
     * Record a seam hit, optionally suspend the current Fiber, and apply any scripted fault.
     *
     * @param array<string, mixed> $context
     */
    public function point(string $name, array $context = []): void
    {
        $seq = ++$this->sequence;
        $fiberName = ScheduleSession::currentFiberName();

        foreach ($this->beforeHooks[$name] ?? [] as $hook) {
            $hook($context, $this);
        }

        $willSuspend = !$this->paused && Fiber::getCurrent() !== null && $this->shouldSuspend($name, $context);
        $this->hits[] = [
            'seq' => $seq,
            'point' => $name,
            'fiber' => $fiberName,
            'context' => $context,
            'suspended' => $willSuspend,
        ];

        if ($willSuspend) {
            Fiber::suspend(new SuspensionPoint($name, $context, $seq));
        }

        foreach ($this->afterHooks[$name] ?? [] as $hook) {
            $hook($context, $this);
        }

        if (!$this->paused) {
            $this->maybeThrow($name, $context);
        }
    }

    /**
     * @return list<array{seq: int, point: string, fiber: string, context: array<string, mixed>, suspended: bool}>
     */
    public function hits(): array
    {
        return $this->hits;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function shouldSuspend(string $name, array $context): bool
    {
        if ($this->suspendAll || isset($this->suspendPoints[$name])) {
            return true;
        }

        if (isset($this->suspendOnce[$name])) {
            foreach ($this->suspendOnce[$name] as $index => $when) {
                if ($when === null || $when($context) === true) {
                    array_splice($this->suspendOnce[$name], $index, 1);

                    return true;
                }
            }
        }

        foreach ($this->suspendPredicates[$name] ?? [] as $predicate) {
            if ($predicate($context) === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function maybeThrow(string $name, array $context): void
    {
        if (!isset($this->failOnce[$name])) {
            return;
        }

        foreach ($this->failOnce[$name] as $index => $entry) {
            $when = $entry['when'];
            if ($when === null || $when($context) === true) {
                array_splice($this->failOnce[$name], $index, 1);

                throw $entry['error'];
            }
        }
    }
}

/**
 * Value yielded by a Fiber when suspended at a seam point.
 */
final readonly class SuspensionPoint
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(
        public string $point,
        public array $context,
        public int $sequence,
    ) {}

    public function describe(): string
    {
        return "{$this->point}#{$this->sequence}";
    }
}
