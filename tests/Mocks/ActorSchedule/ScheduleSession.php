<?php

declare(strict_types=1);

namespace Dapr\Mocks\ActorSchedule;

use Closure;
use Fiber;
use LogicException;
use Throwable;
use WeakMap;

/**
 * Step-by-step deterministic Fiber scheduler supporting start, resume, and forced Fiber abandonment/unwind.
 */
final class ScheduleSession
{
    /** @var ?WeakMap<Fiber, string> */
    private static ?WeakMap $fiberNames = null;

    /** @var array<string, Fiber> */
    private array $fibers = [];

    /** @var array<string, 'unstarted'|'suspended'|'returned'|'threw'|'abandoned'> */
    private array $states = [];

    /** @var array<string, ?SuspensionPoint> */
    private array $suspensions = [];

    /** @var array<string, StepResult> */
    private array $outcomes = [];

    /** @var array<string, bool> */
    private array $unwound = [];

    /** @var list<string> */
    private array $trace = [];

    /** @var ?Closure(string): void */
    private ?Closure $onFiberUnwound;

    /**
     * @param ?Closure(string): void $onFiberUnwound
     */
    public function __construct(?Closure $onFiberUnwound = null)
    {
        $this->onFiberUnwound = $onFiberUnwound;
    }

    /**
     * Attach or replace the callback notified whenever a Fiber in this session is abandoned and unwound.
     *
     * @param Closure(string): void $onFiberUnwound
     */
    public function onFiberUnwound(Closure $onFiberUnwound): self
    {
        $this->onFiberUnwound = $onFiberUnwound;

        return $this;
    }

    public static function currentFiberName(): string
    {
        $current = Fiber::getCurrent();
        if ($current === null) {
            return 'main';
        }

        self::$fiberNames ??= new WeakMap();

        return self::$fiberNames[$current] ?? 'fiber#' . spl_object_id($current);
    }

    /**
     * Register a named Fiber operation without starting it yet.
     *
     * @param Closure(): mixed $operation
     */
    public function spawn(string $name, Closure $operation): self
    {
        if (isset($this->states[$name])) {
            throw new LogicException("Fiber '{$name}' is already registered in this schedule session");
        }

        $fiber = new Fiber(function () use ($name, $operation): mixed {
            $completed = false;
            try {
                $value = $operation();
                $completed = true;

                return $value;
            } catch (Throwable $error) {
                $completed = true;

                return new FiberThrown($error);
            } finally {
                if (!$completed) {
                    $this->unwound[$name] = true;
                    if ($this->onFiberUnwound !== null) {
                        ($this->onFiberUnwound)($name);
                    }
                }
            }
        });

        self::$fiberNames ??= new WeakMap();
        self::$fiberNames[$fiber] = $name;

        $this->fibers[$name] = $fiber;
        $this->states[$name] = 'unstarted';
        $this->suspensions[$name] = null;
        $this->unwound[$name] = false;

        return $this;
    }

    public function start(string $name): StepResult
    {
        $this->assertState($name, 'unstarted', 'start');
        $fiber = $this->fibers[$name];
        $this->trace[] = "start {$name}";

        $yielded = $fiber->start();

        return $this->recordStep($name, $fiber, $yielded);
    }

    public function resume(string $name, mixed $value = null): StepResult
    {
        $this->assertState($name, 'suspended', 'resume');
        $fiber = $this->fibers[$name];
        $at = $this->suspensions[$name]?->describe() ?? 'unknown';
        $this->trace[] = "resume {$name} @ {$at}";

        $yielded = $fiber->resume($value);

        return $this->recordStep($name, $fiber, $yielded);
    }

    /**
     * Start an unstarted Fiber or resume a suspended one.
     */
    public function step(string $name, mixed $value = null): StepResult
    {
        $state = $this->states[$name] ?? throw new LogicException("Unknown fiber '{$name}'");

        return match ($state) {
            'unstarted' => $this->start($name),
            'suspended' => $this->resume($name, $value),
            default => throw new LogicException("Cannot step fiber '{$name}' in state '{$state}'"),
        };
    }

    /**
     * Drive `$name` across any remaining suspension points until it returns or throws.
     */
    public function runToCompletion(string $name, int $maxSteps = 100): StepResult
    {
        $steps = 0;
        while ($this->isRunnable($name)) {
            if (++$steps > $maxSteps) {
                throw new LogicException("Fiber '{$name}' exceeded {$maxSteps} steps without terminating");
            }
            $result = $this->step($name);
            if (!$result->isSuspended()) {
                return $result;
            }
        }

        return $this->outcomes[$name] ?? throw new LogicException("Fiber '{$name}' has no terminal outcome");
    }

    /**
     * Abandon and destroy a suspended Fiber, forcing PHP to unwind its stack and run `finally` blocks.
     */
    public function abandon(string $name): AbandonResult
    {
        $this->assertState($name, 'suspended', 'abandon');
        $at = $this->suspensions[$name];
        $this->trace[] = 'abandon ' . $name . ($at !== null ? " @ {$at->describe()}" : '');

        $unwindError = null;
        try {
            unset($this->fibers[$name]);
            gc_collect_cycles();
        } catch (Throwable $error) {
            $unwindError = $error;
        }

        $unwound = $this->unwound[$name] ?? false;
        $this->states[$name] = 'abandoned';
        $this->suspensions[$name] = null;
        $this->outcomes[$name] = new StepResult($name, 'abandoned', null, null, $unwindError);

        if ($unwindError !== null) {
            $this->trace[] = "  -> {$name} unwound with " . $unwindError::class . ': ' . $unwindError->getMessage();
        } else {
            $this->trace[] = "  -> {$name} unwound (verified=" . ($unwound ? 'true' : 'false') . ')';
        }

        if (!$unwound) {
            throw new LogicException(
                "Abandoning fiber '{$name}' did not trigger PHP Fiber unwind; a stray reference kept it alive",
            );
        }

        return new AbandonResult($name, $at, $unwound, $unwindError);
    }

    public function isUnstarted(string $name): bool
    {
        return ($this->states[$name] ?? null) === 'unstarted';
    }

    public function isSuspended(string $name): bool
    {
        return ($this->states[$name] ?? null) === 'suspended';
    }

    public function isAbandoned(string $name): bool
    {
        return ($this->states[$name] ?? null) === 'abandoned';
    }

    public function isFinished(string $name): bool
    {
        return in_array($this->states[$name] ?? null, ['returned', 'threw', 'abandoned'], true);
    }

    public function isRunnable(string $name): bool
    {
        return in_array($this->states[$name] ?? null, ['unstarted', 'suspended'], true);
    }

    /** @return list<string> */
    public function fiberNames(): array
    {
        return array_keys($this->states);
    }

    /** @return list<string> */
    public function runnableFibers(): array
    {
        $runnable = [];
        foreach ($this->states as $name => $state) {
            if ($state === 'unstarted' || $state === 'suspended') {
                $runnable[] = $name;
            }
        }

        return $runnable;
    }

    /** @return list<string> */
    public function suspendedFibers(): array
    {
        $suspended = [];
        foreach ($this->states as $name => $state) {
            if ($state === 'suspended') {
                $suspended[] = $name;
            }
        }

        return $suspended;
    }

    public function suspendedAt(string $name): ?SuspensionPoint
    {
        return $this->suspensions[$name] ?? null;
    }

    public function outcome(string $name): ?StepResult
    {
        return $this->outcomes[$name] ?? null;
    }

    /** @return list<string> */
    public function trace(): array
    {
        return $this->trace;
    }

    public function formatTrace(): string
    {
        return implode("\n", $this->trace);
    }

    private function recordStep(string $name, Fiber $fiber, mixed $yielded): StepResult
    {
        if ($fiber->isSuspended()) {
            $point = $yielded instanceof SuspensionPoint
                ? $yielded
                : new SuspensionPoint(is_string($yielded) ? $yielded : 'suspend', [], 0);
            $this->states[$name] = 'suspended';
            $this->suspensions[$name] = $point;
            $this->trace[] = "  -> {$name} suspended @ {$point->describe()}";

            return new StepResult($name, 'suspended', $point, null, null);
        }

        $return = $fiber->getReturn();
        unset($this->fibers[$name]);
        $this->suspensions[$name] = null;

        if ($return instanceof FiberThrown) {
            $this->states[$name] = 'threw';
            $result = new StepResult($name, 'threw', null, null, $return->error);
            $this->outcomes[$name] = $result;
            $this->trace[] = "  -> {$name} threw " . $return->error::class . ': ' . $return->error->getMessage();

            return $result;
        }

        $this->states[$name] = 'returned';
        $result = new StepResult($name, 'returned', null, $return, null);
        $this->outcomes[$name] = $result;
        $this->trace[] = "  -> {$name} returned";

        return $result;
    }

    private function assertState(string $name, string $expected, string $action): void
    {
        $actual = $this->states[$name] ?? throw new LogicException("Unknown fiber '{$name}'");
        if ($actual !== $expected) {
            throw new LogicException("Cannot {$action} fiber '{$name}': expected state '{$expected}', got '{$actual}'");
        }
    }
}

/**
 * Internal wrapper so a Fiber can return a caught Throwable without losing unwind detection.
 */
final readonly class FiberThrown
{
    public function __construct(
        public Throwable $error,
    ) {}
}

/**
 * Result of a single start/resume step on a Fiber.
 */
final readonly class StepResult
{
    /**
     * @param 'suspended'|'returned'|'threw'|'abandoned' $status
     */
    public function __construct(
        public string $fiber,
        public string $status,
        public ?SuspensionPoint $suspension,
        public mixed $returnValue,
        public ?Throwable $thrown,
    ) {}

    public function isSuspended(): bool
    {
        return $this->status === 'suspended';
    }

    public function returned(): bool
    {
        return $this->status === 'returned';
    }

    public function threw(?string $class = null): bool
    {
        if ($this->status !== 'threw' || $this->thrown === null) {
            return false;
        }

        return $class === null || $this->thrown instanceof $class;
    }
}

/**
 * Result of abandoning and force-closing a suspended Fiber.
 */
final readonly class AbandonResult
{
    public function __construct(
        public string $fiber,
        public ?SuspensionPoint $suspendedAt,
        public bool $unwound,
        public ?Throwable $unwindError,
    ) {}
}

/**
 * One scheduler decision in a deterministic schedule.
 */
final readonly class ScheduleChoice
{
    /**
     * @param 'step'|'abandon' $kind
     */
    private function __construct(
        public string $kind,
        public string $fiber,
    ) {}

    public static function step(string $fiber): self
    {
        return new self('step', $fiber);
    }

    public static function abandon(string $fiber): self
    {
        return new self('abandon', $fiber);
    }

    public function isAbandon(): bool
    {
        return $this->kind === 'abandon';
    }

    public function describe(): string
    {
        return "{$this->kind}({$this->fiber})";
    }
}

/**
 * A property failure discovered on a concrete schedule.
 */
final readonly class ScheduleFailure
{
    /**
     * @param list<ScheduleChoice> $choices
     * @param list<string>         $trace
     */
    public function __construct(
        public array $choices,
        public array $trace,
        public Throwable $error,
    ) {}

    public function describe(): string
    {
        $path = implode(' -> ', array_map(static fn(ScheduleChoice $c): string => $c->describe(), $this->choices));

        return "Schedule [{$path}] failed: {$this->error->getMessage()}\nTrace:\n" . implode("\n", $this->trace);
    }
}

/**
 * Summary of a bounded schedule exploration run.
 */
final readonly class ScheduleReport
{
    /**
     * @param list<ScheduleFailure> $failures
     */
    public function __construct(
        public int $schedulesExplored,
        public bool $truncated,
        public array $failures,
    ) {}

    public function passed(): bool
    {
        return $this->failures === [];
    }

    public function firstFailure(): ?ScheduleFailure
    {
        return $this->failures[0] ?? null;
    }
}
