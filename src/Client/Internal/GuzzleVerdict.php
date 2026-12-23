<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Handler\CurlFactory;
use GuzzleHttp\Handler\CurlFactoryInterface;
use GuzzleHttp\Handler\EasyHandle;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Stream;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Has Guzzle judge a transfer that it has not made, so that a failed call or an unusual answer looks the same whichever
 * way the call took.
 *
 * @internal
 */
final class GuzzleVerdict implements CurlFactoryInterface
{
    private function __construct() {}

    /**
     * @param int $error what cURL reports
     * @param list<string> $head status line and headers, as far as they have arrived
     * @param resource $body
     */
    // @mago-expect lint:excessive-parameter-list — what is known of a transfer
    public static function of(
        DirectRequest $request,
        \CurlHandle $handle,
        int $error,
        array $head,
        bool $isHeadComplete,
        $body,
    ): ResponseInterface|\Throwable {
        $transfer = new EasyHandle();
        $transfer->handle = $handle;
        $transfer->request = $request->toPsr();
        $transfer->options = ['decode_content' => true];
        $transfer->errno = $error;
        $transfer->headers = $head;
        $transfer->sink = new Stream($body);
        if ($isHeadComplete) {
            try {
                $transfer->createResponse();
            } catch (\Throwable $malformed) {
                $transfer->createResponseException = $malformed;
            }
        }
        try {
            /** @var ResponseInterface */
            return CurlFactory::finish(self::refuse(...), $transfer, new self())->wait();
        } catch (\Throwable $failure) {
            return $failure;
        }
    }

    /**
     * Guzzle repeats a request on its own when a connection closes without a word. Here the caller decides on that.
     *
     * @param array<array-key, mixed> $_
     *
     * @return PromiseInterface<ResponseInterface, mixed>
     */
    private static function refuse(RequestInterface $request, array $_): PromiseInterface
    {
        /** @var PromiseInterface<ResponseInterface, mixed> */
        return Create::rejectionFor(new NetworkException('The connection closed before an answer arrived', $request));
    }

    #[\Override]
    public function create(RequestInterface $request, array $options): EasyHandle
    {
        throw new \LogicException('Guzzle only returns handles to this factory.');
    }

    /** The handle still belongs to the {@see DirectAttempt}. */
    #[\Override]
    public function release(EasyHandle $easy): void
    {
        unset($easy->handle);
    }
}
