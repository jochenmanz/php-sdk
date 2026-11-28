<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Actors\ActorReference;
use Dapr\Actors\Internal\KeyResponse;
use Dapr\Actors\Reminder;
use Dapr\Actors\Timer;
use Dapr\Client\Internal\PromiseHandler;
use Dapr\Client\ReentrancyTokenContext;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Exceptions\KeyNotFound;
use Dapr\Helpers\Hydrator;
use Dapr\Helpers\JsonHelper;
use Dapr\State\Transaction;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

// @mago-expect lint:too-many-methods — actor operations expose paired synchronous and asynchronous entry points sharing one HTTP transport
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

    public function invokeActorMethod(
        string $httpMethod,
        ActorReference $actor,
        string $method,
        mixed $parameter = null,
        string $as = 'array',
    ): mixed {
        return $this->invokeActorMethodAsync($httpMethod, $actor, $method, $parameter, $as)->wait(true);
    }

    /**
     * @return PromiseInterface<mixed>
     */
    public function invokeActorMethodAsync(
        string $httpMethod,
        ActorReference $actor,
        string $method,
        mixed $parameter = null,
        string $as = 'array',
    ): PromiseInterface {
        $uri = $this->actorPath($actor, 'method', $method);
        $options = [];
        if ($this->reentrancyTokenContext?->hasToken()) {
            /** @var non-empty-array<string> $token */
            $token = $this->reentrancyTokenContext->getToken();
            $options['headers']['Dapr-Reentrancy-Id'] = $token;
        }
        if ($httpMethod === 'POST' || $httpMethod === 'PUT') {
            $options['body'] = JsonHelper::encode($parameter);
        }
        $request = match ($httpMethod) {
            'GET' => $this->transport->request('GET', $uri, $options),
            'POST' => $this->transport->request('POST', $uri, $options),
            'PUT' => $this->transport->request('PUT', $uri, $options),
            'DELETE' => $this->transport->request('DELETE', $uri, $options),
            default => throw new \InvalidArgumentException(
                "{$httpMethod} is not a supported actor invocation method. Must be GET/POST/PUT/DELETE",
            ),
        };

        return PromiseHandler::handle($request, static function (ResponseInterface $response) use ($as): mixed {
            /** @var mixed $value */
            $value = JsonHelper::decode($response->getBody()->getContents());

            return Hydrator::hydrate($as, $value);
        });
    }

    /** Encodes each segment after rejecting empty and reserved dot segments. */
    private function actorPath(ActorReference $actor, string ...$segments): string
    {
        $parts = [$actor->getActorType(), $actor->getActorId(), ...$segments];
        foreach ($parts as $part) {
            if (in_array($part, ['', '.', '..'], true)) {
                throw new \InvalidArgumentException("Actor path segment '{$part}' is not a valid identifier");
            }
        }

        return '/v1.0/actors/' . implode('/', array_map(rawurlencode(...), $parts));
    }

    public function saveActorState(ActorReference $actor, Transaction $transaction): bool
    {
        return $this->saveActorStateAsync($actor, $transaction)->wait(true);
    }

    /**
     * @return PromiseInterface<bool>
     */
    public function saveActorStateAsync(ActorReference $actor, Transaction $transaction): PromiseInterface
    {
        if ($transaction->isEmpty()) {
            return new FulfilledPromise(true);
        }

        $options = ['body' => JsonHelper::encode($transaction->getTransaction())];
        return PromiseHandler::handle(
            $this->transport->request('POST', $this->actorPath($actor, 'state'), $options),
            static fn(ResponseInterface $response): bool => $response->getStatusCode() === 204,
        );
    }

    public function getActorState(ActorReference $actor, string $key, string $as = 'array'): mixed
    {
        return $this->getActorStateAsync($actor, $key, $as)->wait(true);
    }

    /**
     * @return PromiseInterface<mixed>
     */
    public function getActorStateAsync(ActorReference $actor, string $key, string $as = 'array'): PromiseInterface
    {
        return PromiseHandler::handle(
            $this->transport->request('GET', $this->actorPath($actor, 'state', $key)),
            fn(ResponseInterface $response): mixed => match ($response->getStatusCode()) {
                KeyResponse::SUCCESS => $this->decodeAs(JsonHelper::decode($response->getBody()->getContents()), $as),
                KeyResponse::KEY_NOT_FOUND => throw new KeyNotFound(),
                default => throw new \UnhandledMatchError(),
            },
        );
    }

    private function decodeAs(mixed $value, string $type): mixed
    {
        return Hydrator::hydrate($type, $value);
    }

    public function createActorReminder(ActorReference $actor, Reminder $reminder): bool
    {
        return $this->createActorReminderAsync($actor, $reminder)->wait(true);
    }

    /**
     * @return PromiseInterface<bool>
     */
    public function createActorReminderAsync(ActorReference $actor, Reminder $reminder): PromiseInterface
    {
        return PromiseHandler::handle(
            $this->transport->request('POST', $this->actorPath($actor, 'reminders', $reminder->name), [
                'body' => JsonHelper::encode($reminder),
            ]),
            static fn(ResponseInterface $response): bool => $response->getStatusCode() === 204,
        );
    }

    public function getActorReminder(ActorReference $actor, string $name): ?Reminder
    {
        return $this->getActorReminderAsync($actor, $name)->wait(true);
    }

    /**
     * @return PromiseInterface<\Dapr\Actors\Reminder|null>
     */
    public function getActorReminderAsync(ActorReference $actor, string $name): PromiseInterface
    {
        return PromiseHandler::handle(
            $this->transport->request('GET', $this->actorPath($actor, 'reminders', $name)),
            static fn(ResponseInterface $response): ?Reminder => $response->getStatusCode() === 200
                ? Reminder::fromApi(
                    $name,
                    // @mago-expect analysis:possibly-invalid-argument — Dapr supplies reminder fields; Reminder::fromApi retains validation of their values
                    (static function (mixed $value): ?array {
                        if ($value !== null && !is_array($value)) {
                            throw new \TypeError('Reminder response must decode to an array or null.');
                        }

                        return $value;
                    })(JsonHelper::decode($response->getBody()->getContents())),
                )
                : null,
        );
    }

    public function deleteActorReminder(ActorReference $actor, string $name): bool
    {
        return $this->deleteActorReminderAsync($actor, $name)->wait(true);
    }

    /**
     * @return PromiseInterface<bool>
     */
    public function deleteActorReminderAsync(ActorReference $actor, string $name): PromiseInterface
    {
        return PromiseHandler::handle(
            $this->transport->request('DELETE', $this->actorPath($actor, 'reminders', $name)),
            static fn(ResponseInterface $response): bool => $response->getStatusCode() === 204,
        );
    }

    public function createActorTimer(ActorReference $actor, Timer $timer): bool
    {
        return $this->createActorTimerAsync($actor, $timer)->wait(true);
    }

    /**
     * @return PromiseInterface<bool>
     */
    public function createActorTimerAsync(ActorReference $actor, Timer $timer): PromiseInterface
    {
        return PromiseHandler::handle(
            $this->transport->request('POST', $this->actorPath($actor, 'timers', $timer->name), [
                'body' => JsonHelper::encode($timer),
            ]),
            static fn(ResponseInterface $response): bool => $response->getStatusCode() === 204,
        );
    }

    public function deleteActorTimer(ActorReference $actor, string $name): bool
    {
        return $this->deleteActorTimerAsync($actor, $name)->wait(true);
    }

    /**
     * @return PromiseInterface<bool>
     */
    public function deleteActorTimerAsync(ActorReference $actor, string $name): PromiseInterface
    {
        return PromiseHandler::handle(
            $this->transport->request('DELETE', $this->actorPath($actor, 'timers', $name)),
            static fn(ResponseInterface $response): bool => $response->getStatusCode() === 204,
        );
    }
}
