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
 * Guzzle handler for a Dapr HTTP client backed by an owned cURL multi handle so the scheduler can poll it while tasks
 * wait. Streaming requests (`stream => true`) route to Guzzle's `StreamHandler`, matching Guzzle's default behavior.
 *
 * Uses a shorter `select_timeout` than Guzzle's 1 s default, which delays wake-ups and starves host event loops.
 *
 * @internal
 */
final class CurlTicker implements Ticker
{
    private CurlMultiHandler $multi;
    private int $inFlight = 0;

    /**
     * @param float $selectTimeout max seconds `curl_multi_select()` may block per tick (`0` never blocks)
     */
    public function __construct(float $selectTimeout)
    {
        $this->multi = new CurlMultiHandler(['select_timeout' => $selectTimeout]);
    }

    /**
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
