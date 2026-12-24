<?php

declare(strict_types=1);

namespace Dapr\Testing;

use Dapr\Client\DaprClient;
use Dapr\Client\Internal\PathSegment;
use Dapr\Client\Internal\Transport\RpcTransport;
use Dapr\Client\Internal\Transport\SidecarTransport;
use Dapr\Exceptions\DaprException;
use Dapr\Testing\Internal\FakeActorStates;
use Dapr\Testing\Internal\FakeAnswers;
use Dapr\Testing\Internal\FakeBroker;
use Dapr\Testing\Internal\FakeRpcs;
use Dapr\Testing\Internal\FakeStateStore;
use Dapr\Testing\Internal\RequestRecord;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use LogicException;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * In-memory sidecar for unit tests: `$client = new FakeSidecar()->client()` requires no Dapr process or network.
 *
 * Simulates state stores (with ETags and transactions) and the state of actors, and records published events. Other
 * endpoints return responses configured via {@see self::respond()}; unconfigured calls throw a `LogicException` so tests
 * cannot pass silently.
 * Component behavior such as TTLs, state queries, and subscriber delivery is not simulated.
 */
final class FakeSidecar implements SidecarTransport, RpcTransport
{
    /** @var list<RecordedRequest> every call, in order */
    public private(set) array $requests = [];

    /** @var list<array{method: string, request: array<string, mixed>}> every gRPC call, in order */
    public private(set) array $rpcs = [];

    private readonly FakeRpcs $fakeRpcs;

    private readonly FakeBroker $broker;

    /** @var array<string, FakeStateStore> */
    private array $stores = [];

    private readonly FakeActorStates $actorStates;

    private readonly FakeAnswers $answers;

    public function __construct()
    {
        $this->answers = new FakeAnswers();
        $this->actorStates = new FakeActorStates();
        $this->broker = new FakeBroker();
        $this->fakeRpcs = new FakeRpcs();
    }

    public function client(): DaprClient
    {
        return DaprClient::over($this, $this);
    }

    /**
     * Configures a persistent stub response for an API route, overriding simulated state and publish endpoints.
     *
     * @param string $path percent-encoded API path without query string (e.g., `/v1.0/secrets/vault/db`)
     * @param mixed $answer JSON-serializable value, `null` for an empty `204`, a PSR-7 response (error statuses fail
     *                      the call just as with a real sidecar), a `Throwable` (such as `SidecarUnavailable`), or a
     *                      closure accepting {@see RecordedRequest} and returning one of those
     *
     * @throws \InvalidArgumentException when `$path` is not a valid queryless API path
     */
    public function respond(string $method, string $path, mixed $answer): self
    {
        $this->answers->always($method, $path, $answer);

        return $this;
    }

    /**
     * Queues a one-shot stub response for the next matching call; see {@see self::respond()}. Queued responses are
     * consumed FIFO before any persistent response configured via `respond()`:
     *
     *     $sidecar->respondOnce('POST', '/v1.0/state/statestore', new Response(409)); // next save throws EtagConflict
     */
    public function respondOnce(string $method, string $path, mixed $answer): self
    {
        $this->answers->once($method, $path, $answer);

        return $this;
    }

    /**
     * Configures a stub response for a service invocation call; see {@see self::respond()} for supported values.
     */
    public function respondToInvoke(string $appId, string $method, mixed $answer, string $httpMethod = 'POST'): self
    {
        $path = '/v1.0/invoke/' . PathSegment::encode($appId) . '/method/' . PathSegment::encodePath($method);

        return $this->respond($httpMethod, $path, $answer);
    }

    /**
     * Configures a persistent stub response for one of the operations the SDK calls over gRPC:
     *
     *     $sidecar->respondToRpc('TaskHubSidecarService/ListInstanceIDs', ['instanceIds' => ['order-1']]);
     *
     * @param string $method service and method, as recorded in {@see self::$rpcs}
     * @param array<string, mixed>|Throwable $answer response fields keyed by their protobuf name, or a failure to throw
     *
     * @throws \InvalidArgumentException when the SDK does not call `$method`, or its response has other fields
     */
    public function respondToRpc(string $method, array|Throwable $answer): self
    {
        $this->fakeRpcs->set($method, $answer);

        return $this;
    }

    /** @internal */
    #[\Override]
    public function call(string $method, array $request): array
    {
        $this->rpcs[] = ['method' => $method, 'request' => $request];

        return $this->fakeRpcs->call($method);
    }

    /**
     * Returns all published events in order, optionally filtered by topic name.
     *
     * @return list<PublishedEvent>
     */
    public function published(?string $topic = null): array
    {
        return array_values(array_filter(
            $this->broker->events,
            static fn(PublishedEvent $event): bool => $topic === null || $event->topic === $topic,
        ));
    }

    /** @internal */
    #[\Override]
    public function request(string $method, string $path, array $options = []): PromiseInterface
    {
        $request = RequestRecord::of($method, $path, $options);
        $this->requests[] = $request;

        $answer =
            $this->answers->for($request) ?? $this->serve($request) ?? throw new LogicException(
                "FakeSidecar has no response for {$request->method} {$request->path}: configure one with "
                . "respond('{$request->method}', '{$request->path}', ...)",
            );
        if ($answer instanceof ResponseInterface) {
            $status = $answer->getStatusCode();
            // Match CurlTransport: treat 3xx as a failure unless forwarded from an invoked app.
            if ($status < 300 || $status < 400 && ($options['forwarded'] ?? false)) {
                return new FulfilledPromise($answer);
            }
            $answer = DaprException::fromResponse($answer);
        }

        // @mago-expect analysis:less-specific-nested-return-statement — a rejected promise has no value type
        return Create::rejectionFor($answer);
    }

    private function serve(RecordedRequest $request): ?ResponseInterface
    {
        $segments = array_map(rawurldecode(...), explode('/', $request->path));
        if (count($segments) < 4 || $segments[1] !== 'v1.0') {
            return null;
        }
        if ($segments[2] === 'state') {
            $this->stores[$segments[3]] ??= new FakeStateStore();

            return $this->stores[$segments[3]]->answer($request, $segments[4] ?? null);
        }
        if ($segments[2] === 'actors') {
            return $this->actorStates->answer($request, array_slice($segments, 3));
        }
        if ($segments[2] === 'publish' && $request->method === 'POST') {
            $this->broker->publish($request, array_slice($segments, 3));

            return new Response(204);
        }

        return null;
    }
}
