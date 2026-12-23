<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Actors\ActorReference;
use Dapr\Actors\Internal\KeyResponse;
use Dapr\Actors\Reminder;
use Dapr\Actors\Timer;
use Dapr\Client\Internal\PathSegment;
use Dapr\Client\Internal\PromiseHandler;
use Dapr\Client\Internal\ResponseJson;
use Dapr\Client\ReentrancyTokenContext;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Concurrency\Await;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\KeyNotFound;
use Dapr\Exceptions\MalformedResponse;
use Dapr\Helpers\Hydrator;
use Dapr\Helpers\JsonHelper;
use Dapr\State\Transaction;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

// @mago-expect lint:too-many-methods — each actor operation is a public method and a private request builder sharing one HTTP transport
class ActorHandler
{
    public function __construct(
        private SidecarTransport $transport,
        private ?ReentrancyTokenContext $reentrancyTokenContext = null,
    ) {}

    /**
     * The context whose token is sent as `Dapr-Reentrancy-Id` on actor calls. The app handler must share it, or the
     * incoming reentrancy id never reaches those calls.
     */
    public function getReentrancyTokenContext(): ?ReentrancyTokenContext
    {
        return $this->reentrancyTokenContext;
    }

    /**
     * @param string $httpMethod `GET`, `POST`, `PUT` or `DELETE`
     *
     * @throws \InvalidArgumentException for any other HTTP method, and for a `$parameter` with `GET` or `DELETE`,
     *                                   which carry no body: it would be dropped, so it is refused instead
     * @throws DaprException when the sidecar or the actor answers with an error status
     */
    public function invokeActorMethod(
        string $httpMethod,
        ActorReference $actor,
        string $method,
        mixed $parameter = null,
        string $as = 'array',
    ): mixed {
        // The hydration is the caller's code and runs after the wait, in the calling task, where it can read the
        // task's context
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

            // An actor of another SDK answers a void method with an empty body
            return $body === '' ? null : ResponseJson::parse($response, $body, 'a JSON value');
        });
    }

    /**
     * The sidecar confirms a write with 204; anything else did not confirm it.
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
     * Sends the transaction to the sidecar; an empty one sends nothing.
     *
     * @throws DaprException when the sidecar refuses it, or answers with any status but `204 No Content`
     */
    public function saveActorState(ActorReference $actor, Transaction $transaction): void
    {
        if ($transaction->isEmpty()) {
            return; // nothing to send, so the task keeps its turn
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
        // The hydration is the caller's code and runs after the wait, in the calling task, where it can read the
        // task's context
        return Hydrator::hydrate($as, Await::on($this->getActorStateRequest($actor, $key), $this->transport));
    }

    /**
     * Reads the key like {@see getActorState()}, but always waits for the answer, so a task of `Concurrent::all()` keeps
     * its turn. For code that must not be suspended, such as the property hooks of {@see \Dapr\Actors\ActorState}: PHP
     * keeps a hook's recursion guard while it is suspended, so a sibling's read of the same property would skip the
     * hook.
     *
     * @internal
     *
     * @throws KeyNotFound when the actor holds no value for the key
     * @throws DaprException for any other error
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
     * @throws DaprException when the sidecar refuses it, or answers with any status but `204 No Content`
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
            static function (ResponseInterface $response) use ($name): ?Reminder {
                if ($response->getStatusCode() !== 200) {
                    return null;
                }
                $body = $response->getBody()->getContents();
                // @mago-expect analysis:mixed-assignment — Dapr supplies reminder fields; validated below before Reminder::fromApi
                $value = ResponseJson::parse($response, $body, 'a JSON object or null');
                if (
                    $value !== null
                    && (
                        !is_array($value)
                        || !ResponseJson::optional($value, [
                            'dueTime' => ['string'],
                            'period' => ['string'],
                            'repetitions' => ['int'],
                        ])
                    )
                ) {
                    throw MalformedResponse::expected('a JSON object of reminder fields or null', $response, $body);
                }

                // The sidecar embeds the data as a JSON value, while Reminder::fromApi() decodes the JSON text of it
                // (as the reminder callback hands it over): encode it again, so "hello" and "123" stay strings
                if (is_array($value) && array_key_exists('data', $value)) {
                    $value['data'] = JsonHelper::encode($value['data']);
                }

                try {
                    // @mago-expect analysis:possibly-invalid-argument — the fields were checked above
                    return Reminder::fromApi($name, $value);
                } catch (\InvalidArgumentException) {
                    throw MalformedResponse::expected(
                        'a reminder with a readable dueTime and period',
                        $response,
                        $body,
                    );
                }
            },
        );
    }

    /**
     * @throws DaprException when the sidecar refuses it, or answers with any status but `204 No Content`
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
     * @throws DaprException when the sidecar refuses it, or answers with any status but `204 No Content`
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
     * @throws DaprException when the sidecar refuses it, or answers with any status but `204 No Content`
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
