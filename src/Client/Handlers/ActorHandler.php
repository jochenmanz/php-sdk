<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Actors\ActorReference;
use Dapr\Actors\Reminder;
use Dapr\Actors\Timer;
use Dapr\Client\Handlers\Internal\ActorSchedules;
use Dapr\Client\Handlers\Internal\ReminderMessage;
use Dapr\Client\Internal\PathSegment;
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

// @mago-expect lint:too-many-methods — one method per actor operation
// @mago-expect lint:cyclomatic-complexity — one small method per actor operation
final class ActorHandler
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
     * Calls a method of an actor. {@see \Dapr\Actors\ActorProxy} does this through the actor's interface.
     *
     * @template T of object
     *
     * @param string $httpMethod `GET`, `POST`, `PUT` or `DELETE`
     * @param class-string<T>|'mixed'|'array'|'string'|'int'|'float'|'bool' $as type of the result; a method without one gives `null`
     *
     * @return ($as is 'mixed' ? mixed : ($as is 'array' ? array<array-key, mixed>|null : ($as is 'string' ? string|null : ($as is 'int' ? int|null : ($as is 'float' ? float|null : ($as is 'bool' ? bool|null : T|null))))))
     *
     * @throws \InvalidArgumentException for unsupported HTTP methods, or when `$parameter` is passed with `GET` or
     *                                   `DELETE` (which carry no request body)
     * @throws \InvalidArgumentException when the result does not fit `$as`
     * @throws DaprException when the sidecar or actor returns an error status
     */
    public function invoke(
        string $httpMethod,
        ActorReference $actor,
        string $method,
        mixed $parameter = null,
        string $as = 'mixed',
    ): mixed {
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

        $response = Await::response($this->transport, $httpMethod, self::path($actor, 'method', $method), $options);
        $body = $response->getBody()->getContents();

        // Actors in other SDKs return an empty body for void methods.
        return Hydrator::hydrate($as, $body === '' ? null : ResponseJson::parse($response, $body, 'a JSON value'));
    }

    /**
     * Persists a state transaction for the actor; empty transactions are skipped without sending a request.
     *
     * @throws DaprException when the sidecar rejects the request or does not return `204 No Content`
     */
    public function saveState(ActorReference $actor, Transaction $transaction): void
    {
        if ($transaction->isEmpty()) {
            return;
        }

        $this->write('POST', self::path($actor, 'state'), $transaction->operations());
    }

    /**
     * Reads one key of an actor's state.
     *
     * @template T of object
     *
     * @param class-string<T>|'mixed'|'array'|'string'|'int'|'float'|'bool' $as type of the value; a stored `null` stays `null`
     *
     * @return ($as is 'mixed' ? mixed : ($as is 'array' ? array<array-key, mixed>|null : ($as is 'string' ? string|null : ($as is 'int' ? int|null : ($as is 'float' ? float|null : ($as is 'bool' ? bool|null : T|null))))))
     *
     * @throws \InvalidArgumentException when the value does not fit `$as`
     * @throws KeyNotFound when the actor has no value for `$key`
     * @throws DaprException on any other error
     */
    public function getState(ActorReference $actor, string $key, string $as = 'mixed'): mixed
    {
        $response = Await::response($this->transport, 'GET', self::path($actor, 'state', $key));

        return match ($response->getStatusCode()) {
            200 => Hydrator::hydrate($as, ResponseJson::value($response, 'a JSON value')),
            204 => throw new KeyNotFound(),
            default => throw DaprException::fromResponse($response),
        };
    }

    /**
     * A reminder with a failure policy goes over the gRPC port of the sidecar, because Dapr's HTTP API ignores the policy. It
     * cannot have data.
     *
     * @throws \InvalidArgumentException when the reminder or the actor ID cannot be sent
     * @throws DaprException when the sidecar rejects the request or does not return `204 No Content`
     */
    public function createReminder(ActorReference $actor, Reminder $reminder): void
    {
        $path = self::path($actor, 'reminders', $reminder->name);
        if ($reminder->failurePolicy !== null) {
            $this->rpc->call('dapr.proto.runtime.v1.Dapr/RegisterActorReminder', ReminderMessage::of(
                $actor,
                $reminder,
                $reminder->failurePolicy,
            ));

            return;
        }
        $this->write('POST', $path, $reminder);
    }

    /**
     * @return Reminder|null null when the actor has no reminder with this name. Dapr does not report the number of
     *                       repetitions, so `repetitions` is `-1`.
     *
     * @throws DaprException when this app does not host the actor, or the sidecar cannot be reached
     */
    public function getReminder(ActorReference $actor, string $name): ?Reminder
    {
        try {
            $response = Await::response($this->transport, 'GET', self::path($actor, 'reminders', $name));
        } catch (DaprException $failure) {
            return ActorSchedules::absent($failure);
        }

        return ActorSchedules::reminders()->one($name, $response);
    }

    /**
     * Lists the reminders of an actor. Dapr does not report the number of repetitions, so
     * `repetitions` is `-1`.
     *
     * @return list<Reminder>
     *
     * @throws DaprException when this app does not host the actor, or the sidecar cannot be reached
     */
    public function listReminders(ActorReference $actor): array
    {
        $response = Await::response($this->transport, 'GET', self::path($actor, 'reminders'));

        return ActorSchedules::reminders()->all($actor, $response);
    }

    /**
     * @throws DaprException when the sidecar rejects the request or does not return `204 No Content`
     */
    public function deleteReminder(ActorReference $actor, string $name): void
    {
        $this->write('DELETE', self::path($actor, 'reminders', $name));
    }

    /**
     * Deletes all reminders of an actor type, or of a single actor. Those of a single actor are deleted one by one, so a
     * failure may leave some of them.
     *
     * @throws \InvalidArgumentException when `$actorType` is empty
     * @throws DaprException when this app does not host the actor type, or the sidecar cannot be reached
     */
    public function deleteReminders(string $actorType, ?string $actorId = null): void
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
        foreach ($this->listReminders($actor) as $reminder) {
            $this->deleteReminder($actor, $reminder->name);
        }
    }

    /**
     * @throws DaprException when the sidecar rejects the request or does not return `204 No Content`
     */
    public function createTimer(ActorReference $actor, Timer $timer): void
    {
        $this->write('POST', self::path($actor, 'timers', $timer->name), $timer);
    }

    /**
     * @return Timer|null null when the actor has no timer with this name
     *
     * @throws DaprException when this sidecar does not own the actor, or cannot be reached
     */
    public function getTimer(ActorReference $actor, string $name): ?Timer
    {
        try {
            $response = Await::response($this->transport, 'GET', self::path($actor, 'timers', $name));
        } catch (DaprException $failure) {
            return ActorSchedules::absent($failure);
        }

        return ActorSchedules::timers()->one($name, $response);
    }

    /**
     * Lists the timers of an actor. Only the sidecar that owns the actor knows them.
     *
     * @return list<Timer>
     *
     * @throws DaprException when this sidecar does not own the actor, or cannot be reached
     */
    public function listTimers(ActorReference $actor): array
    {
        $response = Await::response($this->transport, 'GET', self::path($actor, 'timers'));

        return ActorSchedules::timers()->all($actor, $response);
    }

    /**
     * @throws DaprException when the sidecar rejects the request or does not return `204 No Content`
     */
    public function deleteTimer(ActorReference $actor, string $name): void
    {
        $this->write('DELETE', self::path($actor, 'timers', $name));
    }

    /**
     * Sends a write, which the sidecar must confirm with `204 No Content`.
     *
     * @param mixed $body JSON-encodable; none when null
     *
     * @throws DaprException when the sidecar rejects the request or returns any other status
     */
    private function write(string $method, string $path, mixed $body = null): void
    {
        $options = $body === null ? [] : ['body' => JsonHelper::encode($body)];
        $response = Await::response($this->transport, $method, $path, $options);
        if ($response->getStatusCode() !== 204) {
            throw DaprException::fromResponse($response);
        }
    }

    private static function path(ActorReference $actor, string ...$segments): string
    {
        $parts = [$actor->getActorType(), $actor->getActorId(), ...$segments];

        return '/v1.0/actors/'
        . implode('/', array_map(static fn(string $part): string => PathSegment::encode(
            $part,
            'actor path segment',
        ), $parts));
    }
}
