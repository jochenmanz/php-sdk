<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Actors\IActorReference;
use Dapr\Actors\Internal\Caches\KeyNotFound;
use Dapr\Actors\Internal\KeyResponse;
use Dapr\Actors\Reminder;
use Dapr\Actors\Timer;
use Dapr\Client\ReentrancyTokenContext;
use Dapr\Helpers\Hydrator;
use Dapr\Helpers\JsonHelper;
use Dapr\State\Internal\Transaction;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

// @mago-expect lint:too-many-methods — actor operations expose paired synchronous and asynchronous entry points sharing one HTTP transport
class ActorHandler
{
    public function __construct(
        private Client $httpClient,
        private PromiseHandler $promiseHandler,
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
        IActorReference $actor,
        string $method,
        mixed $parameter = null,
        string $as = 'array',
    ): mixed {
        return $this->invokeActorMethodAsync($httpMethod, $actor, $method, $parameter, $as)->wait(true);
    }

    public function invokeActorMethodAsync(
        string $httpMethod,
        IActorReference $actor,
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
            'GET' => $this->httpClient->getAsync($uri, $options),
            'POST' => $this->httpClient->postAsync($uri, $options),
            'PUT' => $this->httpClient->putAsync($uri, $options),
            'DELETE' => $this->httpClient->deleteAsync($uri, $options),
            default => throw new \InvalidArgumentException(
                "{$httpMethod} is not a supported actor invocation method. Must be GET/POST/PUT/DELETE",
            ),
        };

        return $this->promiseHandler->handle($request, static function (ResponseInterface $response) use ($as): mixed {
            /** @var mixed $value */
            $value = JsonHelper::decode($response->getBody()->getContents());

            return Hydrator::hydrate($as, $value);
        });
    }

    /** Builds an actor endpoint path; actor type, id and every trailing name are user data, so each is one encoded segment. */
    private function actorPath(IActorReference $actor, string ...$segments): string
    {
        return '/v1.0/actors/' . implode('/', array_map(
            rawurlencode(...),
            [$actor->getActorType(), $actor->getActorId(), ...$segments],
        ));
    }

    public function saveActorState(IActorReference $actor, Transaction $transaction): bool
    {
        // @mago-expect analysis:mixed-return-statement — Guzzle promises erase the callback result type
        return $this->saveActorStateAsync($actor, $transaction)->wait(true);
    }

    public function saveActorStateAsync(IActorReference $actor, Transaction $transaction): PromiseInterface
    {
        if ($transaction->isEmpty()) {
            return new FulfilledPromise(true);
        }

        $options = ['body' => JsonHelper::encode($transaction->getTransaction())];
        return $this->promiseHandler->handle(
            $this->httpClient->postAsync(
                $this->actorPath($actor, 'state'),
                $options,
            ),
            static fn(ResponseInterface $response): bool => $response->getStatusCode() === 204,
        );
    }

    public function getActorState(IActorReference $actor, string $key, string $as = 'array'): mixed
    {
        return $this->getActorStateAsync($actor, $key, $as)->wait(true);
    }

    public function getActorStateAsync(IActorReference $actor, string $key, string $as = 'array'): PromiseInterface
    {
        return $this->promiseHandler->handle(
            $this->httpClient->getAsync($this->actorPath($actor, 'state', $key)),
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

    public function createActorReminder(IActorReference $actor, Reminder $reminder): bool
    {
        // @mago-expect analysis:mixed-return-statement — Guzzle promises erase the callback result type
        return $this->createActorReminderAsync($actor, $reminder)->wait(true);
    }

    public function createActorReminderAsync(IActorReference $actor, Reminder $reminder): PromiseInterface
    {
        return $this->promiseHandler->handle(
            $this->httpClient->postAsync(
                $this->actorPath($actor, 'reminders', $reminder->name),
                [
                    'body' => JsonHelper::encode($reminder),
                ],
            ),
            static fn(ResponseInterface $response): bool => $response->getStatusCode() === 204,
        );
    }

    public function getActorReminder(IActorReference $actor, string $name): ?Reminder
    {
        // @mago-expect analysis:mixed-return-statement — Guzzle promises erase the callback result type
        return $this->getActorReminderAsync($actor, $name)->wait(true);
    }

    public function getActorReminderAsync(IActorReference $actor, string $name): PromiseInterface
    {
        return $this->promiseHandler->handle(
            $this->httpClient->getAsync(
                $this->actorPath($actor, 'reminders', $name),
            ),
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

    public function deleteActorReminder(IActorReference $actor, string $name): bool
    {
        // @mago-expect analysis:mixed-return-statement — Guzzle promises erase the callback result type
        return $this->deleteActorReminderAsync($actor, $name)->wait(true);
    }

    public function deleteActorReminderAsync(IActorReference $actor, string $name): PromiseInterface
    {
        return $this->promiseHandler->handle(
            $this->httpClient->deleteAsync(
                $this->actorPath($actor, 'reminders', $name),
            ),
            static fn(ResponseInterface $response): bool => $response->getStatusCode() === 204,
        );
    }

    public function createActorTimer(IActorReference $actor, Timer $timer): bool
    {
        // @mago-expect analysis:mixed-return-statement — Guzzle promises erase the callback result type
        return $this->createActorTimerAsync($actor, $timer)->wait(true);
    }

    public function createActorTimerAsync(IActorReference $actor, Timer $timer): PromiseInterface
    {
        return $this->promiseHandler->handle(
            $this->httpClient->postAsync(
                $this->actorPath($actor, 'timers', $timer->name),
                [
                    'body' => JsonHelper::encode($timer),
                ],
            ),
            static fn(ResponseInterface $response): bool => $response->getStatusCode() === 204,
        );
    }

    public function deleteActorTimer(IActorReference $actor, string $name): bool
    {
        // @mago-expect analysis:mixed-return-statement — Guzzle promises erase the callback result type
        return $this->deleteActorTimerAsync($actor, $name)->wait(true);
    }

    public function deleteActorTimerAsync(IActorReference $actor, string $name): PromiseInterface
    {
        return $this->promiseHandler->handle(
            $this->httpClient->deleteAsync(
                $this->actorPath($actor, 'timers', $name),
            ),
            static fn(ResponseInterface $response): bool => $response->getStatusCode() === 204,
        );
    }
}
