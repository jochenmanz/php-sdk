<?php

declare(strict_types=1);

namespace Dapr\Tracing\Internal;

use Closure;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\TaskCancelled;
use GuzzleHttp\Promise\CancellationException;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use Throwable;

/**
 * One piece of work that OpenTelemetry records: a call to the sidecar, a callback or an activity.
 *
 * The app switches this on by setting up OpenTelemetry. Without it, nothing is created.
 *
 * @phpstan-type Description array{non-empty-string, array<non-empty-string, string>}
 *
 * @internal
 */
final readonly class RecordedSpan
{
    private function __construct(
        private SpanInterface $span,
        private ContextInterface $context,
    ) {}

    /**
     * @param array<string, string> $trace the trace that the call belongs to when OpenTelemetry knows none
     * @param Closure(): Description $describe the name and the attributes
     *
     * @return ?self null when the app records nothing
     */
    public static function ofCall(array $trace, Closure $describe): ?self
    {
        return self::isSetUp() ? self::start(SpanKind::KIND_CLIENT, $trace, $describe) : null;
    }

    /**
     * Runs work that the sidecar has asked for. Spans that the app creates meanwhile belong to it, as do its calls.
     *
     * @template T
     *
     * @param array<string, string> $trace the trace that arrived with the work
     * @param Closure(): Description $describe the name and the attributes
     * @param Closure(?self): T $work
     *
     * @return T
     */
    public static function during(array $trace, Closure $describe, Closure $work): mixed
    {
        $span = self::isSetUp() ? self::start(SpanKind::KIND_SERVER, $trace, $describe) : null;
        if ($span === null) {
            return CurrentTrace::during($trace, static fn(): mixed => $work(null));
        }
        $scope = $span->context->activate();
        try {
            return CurrentTrace::during($span->headers(), static fn(): mixed => $work($span));
        } catch (Throwable $failure) {
            $span->fail($failure);
            throw $failure;
        } finally {
            $scope->detach();
            $span->span->end();
        }
    }

    /**
     * @return array<string, string> the headers that make the receiver continue this span
     */
    public function headers(): array
    {
        $headers = [];
        TraceContextPropagator::getInstance()->inject($headers, null, $this->context);

        /** @var array<string, string> */
        return $headers;
    }

    /**
     * @param int $firstError the lowest HTTP status that is an error for the one who records the span
     */
    public function answered(int $status, int $firstError): void
    {
        $this->span->setAttribute('http.response.status_code', $status);
        if ($status >= $firstError) {
            $this->span->setAttribute('error.type', (string) $status);
            $this->span->setStatus(StatusCode::STATUS_ERROR);
        }
    }

    /**
     * Leaves the message out: it may quote what another app or a store has answered, which belongs in no trace.
     */
    public function fail(Throwable $failure): void
    {
        if ($failure instanceof CancellationException || $failure instanceof TaskCancelled) {
            $this->span->addEvent('cancelled'); // on purpose, such as the losers of a race

            return;
        }
        $status = $failure instanceof DaprException ? $failure->getStatusCode() : null;
        if ($status !== null) {
            $this->span->setAttribute('http.response.status_code', $status);
        }
        $this->span->setAttribute('error.type', $status === null ? $failure::class : (string) $status);
        $this->span->setStatus(StatusCode::STATUS_ERROR);
    }

    public function end(): void
    {
        $this->span->end();
    }

    /**
     * Whether anybody has set OpenTelemetry up, which takes one of these classes. The question must not load them: where the
     * package is installed but not used, that would make every request slower.
     */
    private static function isSetUp(): bool
    {
        return class_exists(Globals::class, autoload: false) || class_exists(Configurator::class, autoload: false);
    }

    /**
     * @param SpanKind::KIND_* $kind
     * @param array<string, string> $trace
     * @param Closure(): Description $describe
     */
    private static function start(int $kind, array $trace, Closure $describe): ?self
    {
        $fiber = new UnknownFiber();
        try {
            $tracer = Globals::tracerProvider()->getTracer('dapr/php-sdk');
            if (!$tracer->isEnabled()) {
                return null;
            }
            $current = Context::getCurrent();
        } finally {
            $fiber->stop();
        }
        $parent = self::parent($fiber->isDetected ? Context::getRoot() : $current, $trace);
        [$name, $attributes] = $describe();
        $span = $tracer
            ->spanBuilder($name)
            ->setParent($parent)
            ->setSpanKind($kind)
            ->setAttributes($attributes)
            ->startSpan();

        return new self($span, $span->storeInContext($parent));
    }

    /**
     * A span that the app has started for the same trace, such as that of its framework, is closer than what arrived.
     *
     * @param array<string, string> $trace
     */
    private static function parent(ContextInterface $current, array $trace): ContextInterface
    {
        $arrived = TraceContextPropagator::getInstance()->extract($trace, null, $current);
        $active = Span::fromContext($current)->getContext();

        return $active->getTraceId() === Span::fromContext($arrived)->getContext()->getTraceId() ? $current : $arrived;
    }
}
