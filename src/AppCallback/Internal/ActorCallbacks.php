<?php

declare(strict_types=1);

namespace Dapr\AppCallback\Internal;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorReference;
use Dapr\Actors\HealthCheck;
use Dapr\Actors\Internal\ActorRuntime;
use Dapr\Actors\Internal\CallbackLoan;
use Dapr\Actors\Reminder;
use Dapr\Client\Internal\ReentrancyTokenContext;
use Dapr\Exceptions\Internal\ActorBusy;
use Dapr\Exceptions\Internal\HttpException;
use Dapr\Exceptions\Internal\MalformedRequest;
use Dapr\Exceptions\Internal\NotFound;
use Dapr\Helpers\Internal\JsonHelper;
use LogicException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Serves actor, actor-config, and health callbacks from the Dapr sidecar.
 *
 * The sidecar treats any status other than `200` as a failed actor callback, so all successes return `200`.
 *
 * @internal
 */
final readonly class ActorCallbacks
{
    public function __construct(
        private ActorRuntime $runtime,
        private ActorConfig $config,
        private HealthCheck $health,
        private ReentrancyTokenContext $reentrancy,
    ) {}

    public function config(): ResponseInterface
    {
        return JsonResponses::json($this->config);
    }

    public function health(): ResponseInterface
    {
        return JsonResponses::empty($this->health->doHealthCheck() ? 200 : 503);
    }

    /**
     * @param array<string, string> $parameters
     */
    public function method(ServerRequestInterface $request, array $parameters): ResponseInterface
    {
        return $this->invoke($request, $parameters, $parameters['method'], RequestBody::json($request));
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

        return $this->invoke($request, $parameters, $callback, $body['data'] ?? null);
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

        // Dapr embeds reminder data as a JSON value, whereas Reminder::fromApi() expects a JSON string; re-encode
        // so string payloads like "hello" or "123" stay quoted.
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

        return $this->turn($request, $parameters, function (Actor $actor) use ($name, $reminder): ResponseInterface {
            $actor->remind($name, $reminder);

            return JsonResponses::empty();
        });
    }

    /**
     * @param array<string, string> $parameters
     */
    public function deactivate(ServerRequestInterface $request, array $parameters): ResponseInterface
    {
        return $this->turn(
            $request,
            $parameters,
            function (Actor $actor) use ($parameters): ResponseInterface {
                $this->runtime->deactivateActor($actor, $parameters['actorType']);

                return JsonResponses::empty();
            },
            deactivating: true,
        );
    }

    /**
     * @param array<string, string> $parameters
     */
    private function invoke(
        ServerRequestInterface $request,
        array $parameters,
        string $method,
        mixed $argument,
    ): ResponseInterface {
        return $this->turn(
            $request,
            $parameters,
            fn(Actor $actor): ResponseInterface => JsonResponses::json($this->runtime->doMethod(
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
        ServerRequestInterface $request,
        array $parameters,
        callable $loan,
        ?string $method = null,
        bool $deactivating = false,
    ): ResponseInterface {
        $type = $parameters['actorType'];
        $run = new CallbackLoan(
            new ActorReference($parameters['actorId'], $type),
            $loan(...),
            $method,
            $deactivating,
            $request->getHeaderLine('Dapr-Reentrancy-Id'),
            $deactivating ? null : $this->reentrancy->recordOutgoingCalls(),
        );

        try {
            // @mago-expect analysis:mixed-assignment — resolveActor returns whatever the loan returns; checked below
            $response = $this->runtime->resolveActor($run->reference, $run);
        } catch (NotFound $exception) {
            // Only return 404 when the base runtime recorded the failure before this loan ran. A `NotFound` from
            // inside the turn or from a runtime override returns 500.
            if (!$run->wasNotFoundWith($exception)) {
                throw new CallbackFailed($exception);
            }

            return JsonResponses::error(404, 'ERR_ACTOR_NOT_FOUND', $exception->getMessage());
        } catch (ActorBusy $exception) {
            // Only an admission refusal of this call (before the actor ran) is safe to retry. Any `ActorBusy` raised
            // inside the turn, hook, or runtime override fails the callback like any other exception.
            if (!$run->wasRefusedWith($exception)) {
                throw $exception;
            }

            return JsonResponses::error(503, 'ERR_ACTOR_BUSY', $exception->getMessage());
        } catch (HttpException $exception) {
            // Treat `MalformedRequest` or `Unauthorized` from inside the turn as an actor failure (500), not a
            // callback validation error (400/401).
            throw new CallbackFailed($exception);
        }

        return $response instanceof ResponseInterface
            ? $response
            : throw new LogicException('An actor turn must produce a response');
    }
}
