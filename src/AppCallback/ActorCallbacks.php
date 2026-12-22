<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorReference;
use Dapr\Actors\ActorRuntime;
use Dapr\Actors\HealthCheck;
use Dapr\Actors\Internal\CallbackLoan;
use Dapr\Actors\Reminder;
use Dapr\Exceptions\Http\ActorBusy;
use Dapr\Exceptions\Http\HttpException;
use Dapr\Exceptions\Http\MalformedRequest;
use Dapr\Exceptions\Http\NotFound;
use Dapr\Helpers\JsonHelper;
use LogicException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The actor, actor-config and health callbacks of the Dapr sidecar.
 *
 * The sidecar treats anything but exactly `200` as a failure of an actor callback, so every success answers `200`.
 *
 * @internal
 */
final readonly class ActorCallbacks
{
    public function __construct(
        private ActorRuntime $runtime,
        private ActorConfig $config,
        private HealthCheck $health,
        private JsonResponses $responses,
    ) {}

    public function config(): ResponseInterface
    {
        return $this->responses->json($this->config);
    }

    public function health(): ResponseInterface
    {
        return $this->responses->empty($this->health->doHealthCheck() ? 200 : 503);
    }

    /**
     * @param array<string, string> $parameters
     */
    public function method(ServerRequestInterface $request, array $parameters): ResponseInterface
    {
        return $this->invoke($parameters, $parameters['method'], RequestBody::json($request));
    }

    /**
     * @param array<string, string> $parameters
     */
    public function timer(ServerRequestInterface $request, array $parameters): ResponseInterface
    {
        $body = RequestBody::object($request);
        // @mago-expect analysis:mixed-assignment — request JSON has no static type; it is checked below
        $callback = $body['callback'] ?? null;
        if (!is_string($callback) || $callback === '') {
            throw new MalformedRequest("Timer '{$parameters['name']}' has no callback method");
        }

        return $this->invoke($parameters, $callback, $body['data'] ?? null);
    }

    /**
     * @param array<string, string> $parameters
     */
    public function reminder(ServerRequestInterface $request, array $parameters): ResponseInterface
    {
        $name = $parameters['name'];
        $body = RequestBody::object($request);
        $dueTime = match (true) {
            !array_key_exists('dueTime', $body), $body['dueTime'] === null => '',
            is_string($body['dueTime']) => $body['dueTime'],
            default => throw new MalformedRequest("Reminder '{$name}' has an invalid dueTime"),
        };
        $period = match (true) {
            !array_key_exists('period', $body), $body['period'] === null => '',
            is_string($body['period']) => $body['period'],
            default => throw new MalformedRequest("Reminder '{$name}' has an invalid period"),
        };
        $repetitions = match (true) {
            !array_key_exists('repetitions', $body), $body['repetitions'] === null => null,
            is_int($body['repetitions']) => $body['repetitions'],
            default => throw new MalformedRequest("Reminder '{$name}' has invalid repetitions"),
        };

        // Dapr embeds the reminder data as a JSON value. Reminder::fromApi() expects the JSON text of that value
        // and decodes it, so encode it again to keep strings such as "hello" or "123" intact.
        try {
            $reminder = Reminder::fromApi($name, [
                'data' => JsonHelper::encode($body['data'] ?? []),
                'dueTime' => $dueTime,
                'period' => $period,
                'repetitions' => $repetitions,
            ]) ?? throw new MalformedRequest("Reminder '{$name}' has no body");
        } catch (\InvalidArgumentException $unreadable) {
            throw new MalformedRequest("Reminder '{$name}' has an unreadable dueTime or period", previous: $unreadable);
        }

        return $this->turn($parameters, function (Actor $actor) use ($name, $reminder): ResponseInterface {
            $actor->remind($name, $reminder);

            return $this->responses->empty();
        });
    }

    /**
     * @param array<string, string> $parameters
     */
    public function deactivate(ServerRequestInterface $request, array $parameters): ResponseInterface
    {
        return $this->turn(
            $parameters,
            function (Actor $actor) use ($parameters): ResponseInterface {
                $this->runtime->deactivateActor($actor, $parameters['actorType']);

                return $this->responses->empty();
            },
            deactivating: true,
        );
    }

    /**
     * @param array<string, string> $parameters
     */
    private function invoke(array $parameters, string $method, mixed $argument): ResponseInterface
    {
        return $this->turn(
            $parameters,
            fn(Actor $actor): ResponseInterface => $this->responses->json($this->runtime->doMethod(
                $actor,
                $method,
                $argument,
            )),
            $method,
        );
    }

    /**
     * @param array<string, string> $parameters
     * @param callable(Actor): ResponseInterface $loan
     */
    private function turn(
        array $parameters,
        callable $loan,
        ?string $method = null,
        bool $deactivating = false,
    ): ResponseInterface {
        $type = $parameters['actorType'];
        $run = new CallbackLoan(new ActorReference($parameters['actorId'], $type), $loan(...), $method, $deactivating);

        try {
            // @mago-expect analysis:mixed-assignment — resolveActor returns whatever the loan returns; checked below
            $response = $this->runtime->resolveActor($run->reference, $run);
        } catch (NotFound $exception) {
            // A 404 requires the base runtime to record the failure before this loan ran. A `NotFound` from
            // inside the turn or from a runtime override fails the callback with 500.
            if (!$run->wasNotFoundWith($exception)) {
                throw new CallbackFailed($exception);
            }

            return $this->responses->error(404, 'ERR_ACTOR_NOT_FOUND', $exception->getMessage());
        } catch (ActorBusy $exception) {
            // Only the runtime's refusal of this very call, before the actor ran, is safe to repeat. Any other busy
            // actor, one that the turn, a hook or a runtime override called, fails the call like any other exception:
            // something may have changed already.
            if (!$run->wasRefusedWith($exception)) {
                throw $exception;
            }

            return $this->responses->error(503, 'ERR_ACTOR_BUSY', $exception->getMessage());
        } catch (HttpException $exception) {
            // The request itself was fine: a `MalformedRequest` or `Unauthorized` from inside the turn is the actor's
            // own failure, not the `400` or `401` of this callback.
            throw new CallbackFailed($exception);
        }

        return $response instanceof ResponseInterface
            ? $response
            : throw new LogicException('An actor turn must produce a response');
    }
}
