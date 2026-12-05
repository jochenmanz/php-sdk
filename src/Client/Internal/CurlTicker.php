<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

use Dapr\Concurrency\Internal\Ticker;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\Handler\Proxy;
use GuzzleHttp\Handler\StreamHandler;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * The Guzzle handler of a Dapr HTTP client: a cURL multi handle the SDK owns, so the scheduler can poll it while
 * tasks wait. Streaming requests (`stream => true`) go to Guzzle's stream handler, as in Guzzle's default handler.
 *
 * Guzzle's own `select_timeout` is one second, which delays a wake-up and starves a host loop, so the SDK picks a
 * short one.
 *
 * @internal
 */
final class CurlTicker implements Ticker
{
    private CurlMultiHandler $multi;
    private int $inFlight = 0;

    /**
     * @param float $selectTimeout seconds one tick may block in `curl_multi_select`; 0 never blocks
     */
    public function __construct(float $selectTimeout)
    {
        $this->multi = new CurlMultiHandler(['select_timeout' => $selectTimeout]);
    }

    /**
     * The handler to give Guzzle: sends through the multi handle and counts what is in flight.
     *
     * @return callable(RequestInterface, array<array-key, mixed>): PromiseInterface<ResponseInterface, mixed>
     */
    public function handler(): callable
    {
        /** @var callable(RequestInterface, array<array-key, mixed>): PromiseInterface<ResponseInterface, mixed> $counted */
        $counted = function (RequestInterface $request, array $options): PromiseInterface {
            $promise = ($this->multi)($request, $options);
            ++$this->inFlight;
            $settled = function (): void {
                --$this->inFlight;
            };
            $promise->then($settled, $settled);

            return $promise;
        };

        return Proxy::wrapStreaming($counted, new StreamHandler());
    }

    #[\Override]
    public function tick(): void
    {
        $this->multi->tick();
    }

    #[\Override]
    public function inFlight(): int
    {
        return $this->inFlight;
    }
}
