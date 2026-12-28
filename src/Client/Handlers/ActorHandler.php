<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Actors\ActorReference;
use Dapr\Actors\Reminder;
use Dapr\Actors\Timer;
use Dapr\Client\Handlers\Internal\ActorSchedules;
use Dapr\Client\Handlers\Internal\AllOrNone;
use Dapr\Client\Handlers\Internal\ReminderMessage;
use Dapr\Client\Internal\PathSegment;
use Dapr\Client\Internal\ReentrancyTokenContext;
use Dapr\Client\Internal\ResponseJson;
use Dapr\Client\Internal\Transport\CurlTransport;
use Dapr\Client\Internal\Transport\RpcTransport;
use Dapr\Client\Internal\Transport\SidecarTransport;
use Dapr\Concurrency\Internal\Await;
use Dapr\Exceptions\DaprException;
use Dapr\Helpers\Internal\Hydrator;
use Dapr\Helpers\Internal\JsonHelper;
use Dapr\State\Internal\Transaction;
use Dapr\Tracing\Internal\TracedCall;
use Psr\Http\Message\ResponseInterface;

final class ActorHandler
{
    /**
     * @internal use the property of {@see \Dapr\Client\DaprClient}
     *
     * @param RpcTransport $rpc for the operations without an HTTP API
     */
    public function __construct(
        private SidecarTransport $transport,
        private ReentrancyTokenContext $reentrancy,
        private RpcTransport $rpc,
    ) {}

    /**
     * @internal the actor runtime tells the actors of different apps on one machine apart with it
     *
     * @return string the same in all processes that use the same sidecar; a fake one belongs to its process
     */
    public function sidecar(): string
    {
        return $this->transport instanceof CurlTransport
            ? $this->transport->address()
            : getmypid() . '#' . spl_object_id($this->transport);
    }

    /**
     * Calls a method of an actor. {@see \Dapr\Actors\ActorProxy} does this through the actor's interface.
     *
     * @template T of object
     *
     * @param class-string<T>|'mixed'|'array'|'string'|'int'|'float'|'bool' $as type of the result; a method without one gives `null`
     *
     * @return ($as is 'mixed' ? mixed : ($as is 'array' ? array<array-key, mixed>|null : ($as is 'string' ? string|null : ($as is 'int' ? int|null : ($as is 'float' ? float|null : ($as is 'bool' ? bool|null : T|null))))))
     *
     * @throws \InvalidArgumentException when the result does not fit `$as`
     * @throws DaprException when the sidecar or actor returns an error status
     */
    public function invoke(ActorReference $actor, string $method, mixed $parameter = null, string $as = 'mixed'): mixed
    {
        $options = [];
        if ($this->reentrancy->hasToken()) {
            /** @var non-empty-array<string> $token */
            $token = $this->reentrancy->getToken();
            $options['headers']['Dapr-Reentrancy-Id'] = $token;
        }
        $options['body'] = JsonHelper::encode($parameter);
        $path = self::path($actor, 'method', $method);
        $send = fn(): ResponseInterface => Await::response($this->transport, 'POST', $path, $options);
        $calls = $this->reentrancy->outgoingCalls();
        $response = $calls === null ? $send() : $calls->track($send);
        $body = $response->getBody()->getContents();

        // Actors in other SDKs return an empty body for void methods.
        return Hydrator::hydrate($as, $body === '' ? null : ResponseJson::parse($response, $body, 'a JSON value'));
    }

    /**
     * @internal the actor runtime loads and commits states here
     *
     * Persists a state transaction for the actor; empty transactions are skipped without sending a request.
     *
     * @throws DaprException when the sidecar rejects the request or does not return `204 No Content`
     */
    public function saveState(ActorReference $actor, Transaction $transaction): void
    {
        if ($transaction->isEmpty()) {
            return;
        }

        $this->write('POST', self::path($actor, 'state'), $transaction->json());
    }

    /**
     * @internal the actor runtime loads states here
     *
     * Reads several keys of an actor's state at the same time.
     *
     * @param list<string> $keys
     *
     * @return array<string, mixed> without the keys that have no value
     *
     * @throws DaprException when a read fails, which cancels the others, or when an answer is not usable, which shows only
     *                       after all reads
     */
    public function getStates(ActorReference $actor, array $keys): array
    {
        $reads = [];
        try {
            foreach ($keys as $key) {
                $reads[] = TracedCall::send($this->transport, 'GET', self::path($actor, 'state', $key));
            }
        } catch (\Throwable $failure) {
            AllOrNone::cancelAll($reads);
            throw $failure;
        }
        Await::on(AllOrNone::settle($reads), $this->transport);
        $values = [];
        foreach ($reads as $index => $read) {
            $response = $read->wait();
            if ($response->getStatusCode() === 204) {
                continue;
            }
            $values[$keys[$index]] = $response->getStatusCode() === 200
                ? ResponseJson::value($response, 'a JSON value')
                : throw DaprException::fromResponse($response);
        }

        return $values;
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
        $this->write('POST', $path, JsonHelper::encode($reminder));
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
        $this->write('POST', self::path($actor, 'timers', $timer->name), JsonHelper::encode($timer));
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
     * @param ?string $body JSON
     *
     * @throws DaprException when the sidecar rejects the request or returns any other status
     */
    private function write(string $method, string $path, ?string $body = null): void
    {
        $options = $body === null ? [] : ['body' => $body];
        $response = Await::response($this->transport, $method, $path, $options);
        if ($response->getStatusCode() !== 204) {
            throw DaprException::fromResponse($response);
        }
    }

    private static function path(ActorReference $actor, string ...$segments): string
    {
        $parts = [$actor->actorType, $actor->id, ...$segments];

        return '/v1.0/actors/'
        . implode('/', array_map(static fn(string $part): string => PathSegment::encode(
            $part,
            'actor path segment',
        ), $parts));
    }
}
