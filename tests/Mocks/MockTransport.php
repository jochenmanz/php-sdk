<?php

declare(strict_types=1);

namespace Dapr\Tests\Mocks;

use Closure;
use Dapr\Client\Internal\Transport\SidecarTransport;
use Dapr\Exceptions\DaprException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;

/**
 * Gives the queued answers in order and keeps the requests.
 */
final class MockTransport implements SidecarTransport, \Countable
{
    /** @var list<array{request: Request, options: array<string, mixed>}> */
    public array $history = [];

    /** Whether actors have no state yet: reads of it need no queued answer and are not kept. */
    public bool $withoutActorState = false;

    /**
     * @param list<array{request: Request, options: array<string, mixed>}> $history also receives the requests
     * @param list<ResponseInterface|\Throwable|Closure(Request, array<string, mixed>): (ResponseInterface|\Throwable|PromiseInterface<ResponseInterface>)> $answers
     */
    public function __construct(
        private array $answers = [],
        array &$history = [],
    ) {
        $this->history = &$history;
    }

    public function append(ResponseInterface|\Throwable|Closure ...$answers): void
    {
        array_push($this->answers, ...$answers);
    }

    /** The number of answers that nobody has asked for. */
    #[\Override]
    public function count(): int
    {
        return count($this->answers);
    }

    public function lastRequest(): ?Request
    {
        return array_last($this->history)['request'] ?? null;
    }

    #[\Override]
    public function request(string $method, string $path, array $options = []): PromiseInterface
    {
        if ($this->withoutActorState && $method === 'GET' && preg_match('#^/v1\.0/actors/[^/]+/[^/]+/state/#', $path)) {
            return Create::promiseFor(new Response(204));
        }
        $query = $options['query'] ?? '';
        $query = is_array($query) ? http_build_query($query, '', '&', PHP_QUERY_RFC3986) : $query;
        $request = new Request(
            $method,
            $query === '' ? $path : "{$path}?{$query}",
            [
                ...array_filter(
                    ['Content-Type' => 'application/json'],
                    static fn(string $name): bool => !array_any(
                        array_keys($options['headers'] ?? []),
                        static fn(string $given): bool => strcasecmp($given, $name) === 0,
                    ),
                    ARRAY_FILTER_USE_KEY,
                ),
                ...($options['headers'] ?? []),
            ],
            $options['body'] ?? '',
        );
        $answer = array_shift($this->answers) ?? throw new \OutOfBoundsException("No answer queued for {$method} {$path}");
        // A closure may suspend. The order of the history is the one of the answers.
        $answer = $answer instanceof Closure ? $answer($request, $options) : $answer;
        $this->history[] = ['request' => $request, 'options' => $options];

        return Create::promiseFor($answer instanceof \Throwable ? Create::rejectionFor($answer) : $answer)->then(
            // As CurlTransport does
            static fn(ResponseInterface $response): ResponseInterface => intdiv($response->getStatusCode(), 100) === 2
            || intdiv($response->getStatusCode(), 100) === 3 && ($options['forwarded'] ?? false)
                ? $response
                : throw DaprException::fromResponse($response),
        );
    }
}
