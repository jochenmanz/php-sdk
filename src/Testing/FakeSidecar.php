<?php

declare(strict_types=1);

namespace Dapr\Testing;

use Dapr\Client\DaprClient;
use Dapr\Client\Internal\PathSegment;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Exceptions\DaprException;
use Dapr\Testing\Internal\FakeAnswers;
use Dapr\Testing\Internal\FakeStateStore;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use LogicException;
use Psr\Http\Message\ResponseInterface;

/**
 * An in-memory sidecar for unit tests: `$client = new FakeSidecar()->client()` needs no Dapr and no network.
 *
 * It keeps state (with ETags and transactions) and records published events. Every other API answers what
 * {@see self::respond()} was given; a call without an answer throws a `LogicException`, so a test cannot pass by
 * accident. Component behaviour such as TTLs, state queries and delivery to subscribers is not simulated.
 */
final class FakeSidecar implements SidecarTransport
{
    /** @var list<RecordedRequest> every call, in order */
    public private(set) array $requests = [];

    /** @var list<PublishedEvent> */
    private array $published = [];

    /** @var array<string, FakeStateStore> */
    private array $stores = [];

    private readonly FakeAnswers $answers;

    public function __construct()
    {
        $this->answers = new FakeAnswers();
    }

    public function client(): DaprClient
    {
        return DaprClient::create(transport: $this);
    }

    /**
     * Sets the answer to an API call, also for the state and publish calls the fake otherwise serves itself. It stays
     * until it is replaced.
     *
     * @param string $path the percent-encoded API path without the query, such as `/v1.0/secrets/vault/db`
     * @param mixed $answer a value to send as JSON, `null` for an empty `204`, a PSR-7 response (an error status fails
     *                      the call as it does with a real sidecar), a throwable such as `SidecarUnavailable` to fail
     *                      with, or a closure that takes the {@see RecordedRequest} and returns one of these
     *
     * @throws \InvalidArgumentException for a path no call can have
     */
    public function respond(string $method, string $path, mixed $answer): self
    {
        $this->answers->always($method, $path, $answer);

        return $this;
    }

    /**
     * Sets the answer to the next such call only; see {@see self::respond()}. Several are used up in the order they
     * were set, before any other answer. So a call can fail once and then work:
     *
     *     $sidecar->respondOnce('POST', '/v1.0/state/statestore', new Response(409)); // the next save: EtagConflict
     */
    public function respondOnce(string $method, string $path, mixed $answer): self
    {
        $this->answers->once($method, $path, $answer);

        return $this;
    }

    /**
     * Sets the answer of another app's method to service invocation; see {@see self::respond()} for the answer.
     */
    public function respondToInvoke(string $appId, string $method, mixed $answer, string $httpMethod = 'POST'): self
    {
        $path = '/v1.0/invoke/' . PathSegment::encode($appId) . '/method/' . PathSegment::encodePath($method);

        return $this->respond($httpMethod, $path, $answer);
    }

    /**
     * The events published so far, in order, optionally of one topic only.
     *
     * @return list<PublishedEvent>
     */
    public function published(?string $topic = null): array
    {
        return array_values(array_filter(
            $this->published,
            static fn(PublishedEvent $event): bool => $topic === null || $event->topic === $topic,
        ));
    }

    #[\Override]
    public function request(string $method, string $path, array $options = []): PromiseInterface
    {
        $request = RecordedRequest::fromOptions($method, $path, $options);
        $this->requests[] = $request;

        $answer =
            $this->answers->for($request) ?? $this->serve($request) ?? throw new LogicException(
                "FakeSidecar has no answer to {$request->method} {$request->path}: set one with "
                . "respond('{$request->method}', '{$request->path}', ...)",
            );
        if ($answer instanceof ResponseInterface) {
            $status = $answer->getStatusCode();
            // As GuzzleTransport does: a 3xx is a failure unless it is the invoked app's own answer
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
        if ($segments[2] === 'publish' && $request->method === 'POST') {
            $this->published = [
                ...$this->published,
                ...PublishedEvent::fromRequest($request, array_slice($segments, 3)),
            ];

            return new Response(204);
        }

        return null;
    }
}
