<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Actors\ActorReference;
use Dapr\Actors\Internal\KeyResponse;
use Dapr\Actors\Reminder;
use Dapr\Actors\Timer;
use Dapr\Client\Handlers\Internal\ActorSchedules;
use Dapr\Client\Internal\PathSegment;
use Dapr\Client\Internal\PromiseHandler;
use Dapr\Client\Internal\ResponseJson;
use Dapr\Client\ReentrancyTokenContext;
use Dapr\Client\SidecarConfig;
use Dapr\Client\Transport\GrpcTransport;
use Dapr\Client\Transport\RpcTransport;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Concurrency\Internal\Await;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\KeyNotFound;
use Dapr\Helpers\Internal\Hydrator;
use Dapr\Helpers\Internal\JsonHelper;
use Dapr\State\Transaction;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

// @mago-expect lint:too-many-methods — each actor operation has a public method and private request builder sharing one transport
class ActorHandler
{
    private RpcTransport $rpc;

    /**
     * @param ?RpcTransport $rpc for the operations without an HTTP API; connects to `DAPR_GRPC_ENDPOINT` or
     *                           `DAPR_GRPC_PORT` when omitted
     */
    public function __construct(
        private SidecarTransport $transport,
        private ?ReentrancyTokenContext $reentrancyTokenContext = null,
        ?RpcTransport $rpc = null,
    ) {
        $this->rpc = $rpc ?? new GrpcTransport(SidecarConfig::fromEnvironment());
    }

    /**
     * Returns the context whose token is sent as `Dapr-Reentrancy-Id` on actor calls.
     * The app handler must share this instance so incoming reentrancy tokens propagate to outbound calls.
     */
    public function getReentrancyTokenContext(): ?ReentrancyTokenContext
    {
        return $this->reentrancyTokenContext;
    }

    /**
     * @param string $httpMethod `GET`, `POST`, `PUT` or `DELETE`
     *
     * @throws \InvalidArgumentException for unsupported HTTP methods, or when `$parameter` is passed with `GET` or
     *                                   `DELETE` (which carry no request body)
     * @throws DaprException when the sidecar or actor returns an error status
     */
    public function invokeActorMethod(
        string $httpMethod,
        ActorReference $actor,
        string $method,
        mixed $parameter = null,
        string $as = 'array',
    ): mixed {
        // Hydrate after awaiting so user code runs in the calling task and sees its context.
        return Hydrator::hydrate($as, Await::on(
            $this->invokeActorMethodRequest($httpMethod, $actor, $method, $parameter),
            $this->transport,
        ));
    }

    /**
     * @return PromiseInterface<mixed>
     */
    private function invokeActorMethodRequest(
        string $httpMethod,
        ActorReference $actor,
        string $method,
        mixed $parameter = null,
    ): PromiseInterface {
        $uri = $this->actorPath($actor, 'method', $method);
        $options = [];
        if ($this->reentrancyTokenContext?->hasToken()) {
            /** @var non-empty-array<string> $token */
            $token = $this->reentrancyTokenContext->getToken();
            $options['headers']['Dapr-Reentrancy-Id'] = $token;
        }
        $carriesBody = match ($httpMethod) {
            'POST', 'PUT' => true,
            'GET', 'DELETE' => false,
            default => throw new \InvalidArgumentException(
                "{$httpMethod} is not a supported actor invocation method. Must be GET/POST/PUT/DELETE",
            ),
        };
        if (!$carriesBody && $parameter !== null) {
            throw new \InvalidArgumentException(
                "{$httpMethod} carries no body, so the actor method parameter would be dropped. Use POST or PUT to send one.",
            );
        }
        if ($carriesBody) {
            $options['body'] = JsonHelper::encode($parameter);
        }
        $request = $this->transport->request($httpMethod, $uri, $options);

        return PromiseHandler::handle($request, static function (ResponseInterface $response): mixed {
            $body = $response->getBody()->getContents();

            // Actors in other SDKs return an empty body for void methods.
            return $body === '' ? null : ResponseJson::parse($response, $body, 'a JSON value');
        });
    }

    /**
     * Throws unless the sidecar confirmed the write with `204 No Content`.
     *
     * @throws DaprException for any other status
     */
    private static function confirmNoContent(ResponseInterface $response): null
    {
        if ($response->getStatusCode() !== 204) {
            throw DaprException::fromResponse($response);
        }

        return null;
    }

    private function actorPath(ActorReference $actor, string ...$segments): string
    {
        $parts = [$actor->getActorType(), $actor->getActorId(), ...$segments];

        return '/v1.0/actors/'
        . implode('/', array_map(static fn(string $part): string => PathSegment::encode(
            $part,
            'actor path segment',
        ), $parts));
    }

    /**
     * Persists a state transaction for the actor; empty transactions are skipped without sending a request.
     *
     * @throws DaprException when the sidecar rejects the request or does not return `204 No Content`
     */
    public function saveActorState(ActorReference $actor, Transaction $transaction): void
    {
        if ($transaction->isEmpty()) {
            return;
        }

        Await::on($this->saveActorStateRequest($actor, $transaction), $this->transport);
    }

    /**
     * @return PromiseInterface<null>
     */
    private function saveActorStateRequest(ActorReference $actor, Transaction $transaction): PromiseInterface
    {
        $options = ['body' => JsonHelper::encode($transaction->getTransaction())];
        return PromiseHandler::handle(
            $this->transport->request('POST', $this->actorPath($actor, 'state'), $options),
            self::confirmNoContent(...),
        );
    }

    public function getActorState(ActorReference $actor, string $key, string $as = 'array'): mixed
    {
        // Hydrate after awaiting so user code runs in the calling task and sees its context.
        return Hydrator::hydrate($as, Await::on($this->getActorStateRequest($actor, $key), $this->transport));
    }

    /**
     * Reads state like {@see getActorState()} but always blocks instead of suspending. Intended for code that must not
     * suspend—such as {@see \Dapr\Actors\ActorState} property hooks, where PHP keeps the recursion guard active
     * across suspension, causing sibling reads of the same property to bypass the hook.
     *
     * @internal
     *
     * @throws KeyNotFound when the actor has no value for `$key`
     * @throws DaprException on any other error
     */
    public function getActorStateBlocking(ActorReference $actor, string $key): mixed
    {
        return Hydrator::hydrate('array', $this->getActorStateRequest($actor, $key)->wait());
    }

    /**
     * @return PromiseInterface<mixed>
     */
    private function getActorStateRequest(ActorReference $actor, string $key): PromiseInterface
    {
        return PromiseHandler::handle(
            $this->transport->request('GET', $this->actorPath($actor, 'state', $key)),
            static fn(ResponseInterface $response): mixed => match ($response->getStatusCode()) {
                KeyResponse::SUCCESS => ResponseJson::value($response, 'a JSON value'),
                KeyResponse::KEY_NOT_FOUND => throw new KeyNotFound(),
                default => throw DaprException::fromResponse($response),
            },
        );
    }

    /**
     * @throws DaprException when the sidecar rejects the request or does not return `204 No Content`
     */
    public function createActorReminder(ActorReference $actor, Reminder $reminder): void
    {
        Await::on($this->createActorReminderRequest($actor, $reminder), $this->transport);
    }

    /**
     * @return PromiseInterface<null>
     */
    private function createActorReminderRequest(ActorReference $actor, Reminder $reminder): PromiseInterface
    {
        return PromiseHandler::handle(
            $this->transport->request('POST', $this->actorPath($actor, 'reminders', $reminder->name), [
                'body' => JsonHelper::encode($reminder),
            ]),
            self::confirmNoContent(...),
        );
    }

    /**
     * @return Reminder|null null when the actor has no reminder with this name. Dapr does not report the number of
     *                       repetitions, so `repetitions` is `-1`.
     *
     * @throws DaprException when this app does not host the actor, or the sidecar cannot be reached
     */
    public function getActorReminder(ActorReference $actor, string $name): ?Reminder
    {
        return Await::on($this->getActorReminderRequest($actor, $name), $this->transport);
    }

    /**
     * @return PromiseInterface<\Dapr\Actors\Reminder|null>
     */
    private function getActorReminderRequest(ActorReference $actor, string $name): PromiseInterface
    {
        return PromiseHandler::handle(
            $this->transport->request('GET', $this->actorPath($actor, 'reminders', $name)),
            static fn(ResponseInterface $response): ?Reminder => ActorSchedules::reminders()->one($name, $response),
            ActorSchedules::absent(...),
        );
    }

    /**
     * Lists the reminders of an actor. Dapr does not report the number of repetitions, so
     * `repetitions` is `-1`.
     *
     * @return list<Reminder>
     *
     * @throws DaprException when this app does not host the actor, or the sidecar cannot be reached
     */
    public function listActorReminders(ActorReference $actor): array
    {
        return Await::on($this->listActorRemindersRequest($actor), $this->transport);
    }

    /**
     * @return PromiseInterface<list<Reminder>>
     */
    private function listActorRemindersRequest(ActorReference $actor): PromiseInterface
    {
        return PromiseHandler::handle(
            $this->transport->request('GET', $this->actorPath($actor, 'reminders')),
            /** @return list<Reminder> */
            static fn(ResponseInterface $response): array => ActorSchedules::reminders()->all($actor, $response),
        );
    }

    /**
     * @throws DaprException when the sidecar rejects the request or does not return `204 No Content`
     */
    public function deleteActorReminder(ActorReference $actor, string $name): void
    {
        Await::on($this->deleteActorReminderRequest($actor, $name), $this->transport);
    }

    /**
     * @return PromiseInterface<null>
     */
    private function deleteActorReminderRequest(ActorReference $actor, string $name): PromiseInterface
    {
        return PromiseHandler::handle(
            $this->transport->request('DELETE', $this->actorPath($actor, 'reminders', $name)),
            self::confirmNoContent(...),
        );
    }

    /**
     * Deletes all reminders of an actor type, or of a single actor. Those of a single actor are deleted one by one, so a
     * failure may leave some of them.
     *
     * @throws \InvalidArgumentException when `$actorType` is empty
     * @throws DaprException when this app does not host the actor type, or the sidecar cannot be reached
     */
    public function deleteActorReminders(string $actorType, ?string $actorId = null): void
    {
        if ($actorType === '' || $actorId === '') {
            throw new \InvalidArgumentException('The actor type and ID must not be empty');
        }
        if ($actorId === null) {
            $this->rpc->call('dapr.proto.runtime.v1.Dapr/UnregisterActorRemindersByType', ['actor_type' => $actorType]);

            return;
        }
        // Dapr can do this in one call too, but looks the reminders up by a prefix: for the actor `a`, it would also delete
        // those of `a||b`.
        $actor = new ActorReference($actorId, $actorType);
        foreach ($this->listActorReminders($actor) as $reminder) {
            $this->deleteActorReminder($actor, $reminder->name);
        }
    }

    /**
     * @throws DaprException when the sidecar rejects the request or does not return `204 No Content`
     */
    public function createActorTimer(ActorReference $actor, Timer $timer): void
    {
        Await::on($this->createActorTimerRequest($actor, $timer), $this->transport);
    }

    /**
     * @return PromiseInterface<null>
     */
    private function createActorTimerRequest(ActorReference $actor, Timer $timer): PromiseInterface
    {
        return PromiseHandler::handle(
            $this->transport->request('POST', $this->actorPath($actor, 'timers', $timer->name), [
                'body' => JsonHelper::encode($timer),
            ]),
            self::confirmNoContent(...),
        );
    }

    /**
     * @return Timer|null null when the actor has no timer with this name
     *
     * @throws DaprException when this sidecar does not own the actor, or cannot be reached
     */
    public function getActorTimer(ActorReference $actor, string $name): ?Timer
    {
        return Await::on($this->getActorTimerRequest($actor, $name), $this->transport);
    }

    /**
     * @return PromiseInterface<Timer|null>
     */
    private function getActorTimerRequest(ActorReference $actor, string $name): PromiseInterface
    {
        return PromiseHandler::handle(
            $this->transport->request('GET', $this->actorPath($actor, 'timers', $name)),
            static fn(ResponseInterface $response): ?Timer => ActorSchedules::timers()->one($name, $response),
            ActorSchedules::absent(...),
        );
    }

    /**
     * Lists the timers of an actor. Only the sidecar that owns the actor knows them.
     *
     * @return list<Timer>
     *
     * @throws DaprException when this sidecar does not own the actor, or cannot be reached
     */
    public function listActorTimers(ActorReference $actor): array
    {
        return Await::on($this->listActorTimersRequest($actor), $this->transport);
    }

    /**
     * @return PromiseInterface<list<Timer>>
     */
    private function listActorTimersRequest(ActorReference $actor): PromiseInterface
    {
        return PromiseHandler::handle(
            $this->transport->request('GET', $this->actorPath($actor, 'timers')),
            /** @return list<Timer> */
            static fn(ResponseInterface $response): array => ActorSchedules::timers()->all($actor, $response),
        );
    }

    /**
     * @throws DaprException when the sidecar rejects the request or does not return `204 No Content`
     */
    public function deleteActorTimer(ActorReference $actor, string $name): void
    {
        Await::on($this->deleteActorTimerRequest($actor, $name), $this->transport);
    }

    /**
     * @return PromiseInterface<null>
     */
    private function deleteActorTimerRequest(ActorReference $actor, string $name): PromiseInterface
    {
        return PromiseHandler::handle(
            $this->transport->request('DELETE', $this->actorPath($actor, 'timers', $name)),
            self::confirmNoContent(...),
        );
    }
}
