<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\Internal\PromiseHandler;
use Dapr\Client\Transport\SidecarTransport;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/** Dapr 1.19 binary store API (alpha1). File bodies are raw bytes. */
class BinaryStoreHandler
{
    public function __construct(
        private SidecarTransport $transport,
    ) {}

    public function set(
        string $storeName,
        string $fileName,
        string|StreamInterface $data,
        bool $overwrite = false,
    ): void {
        $this->setAsync($storeName, $fileName, $data, $overwrite)->wait(true);
    }

    /** @return PromiseInterface<null> */
    // @mago-expect lint:no-boolean-flag-parameter — matches the binary store's overwrite option.
    public function setAsync(
        string $storeName,
        string $fileName,
        string|StreamInterface $data,
        bool $overwrite = false,
    ): PromiseInterface {
        return PromiseHandler::handle(
            $this->transport->request($overwrite ? 'PUT' : 'POST', self::path($storeName, $fileName), [
                'headers' => ['Content-Type' => 'application/octet-stream'],
                'body' => $data,
            ]),
            static fn(ResponseInterface $response): null => null,
        );
    }

    public function get(string $storeName, string $fileName): string
    {
        return $this->getAsync($storeName, $fileName)->wait(true);
    }

    /** @return PromiseInterface<string> */
    public function getAsync(string $storeName, string $fileName): PromiseInterface
    {
        return PromiseHandler::handle(
            $this->transport->request('GET', self::path($storeName, $fileName)),
            static fn(ResponseInterface $response): string => $response->getBody()->getContents(),
        );
    }

    /** The caller owns the returned stream and should close it after reading. */
    public function getStream(string $storeName, string $fileName): StreamInterface
    {
        return $this->getStreamAsync($storeName, $fileName)->wait(true);
    }

    /** @return PromiseInterface<StreamInterface> */
    public function getStreamAsync(string $storeName, string $fileName): PromiseInterface
    {
        return PromiseHandler::handle(
            $this->transport->request('GET', self::path($storeName, $fileName), ['stream' => true]),
            static fn(ResponseInterface $response): StreamInterface => $response->getBody(),
        );
    }

    public function delete(string $storeName, string $fileName): void
    {
        $this->deleteAsync($storeName, $fileName)->wait(true);
    }

    /** @return PromiseInterface<null> */
    public function deleteAsync(string $storeName, string $fileName): PromiseInterface
    {
        return PromiseHandler::handle(
            $this->transport->request('DELETE', self::path($storeName, $fileName)),
            static fn(ResponseInterface $response): null => null,
        );
    }

    private static function path(string $storeName, string $fileName): string
    {
        return '/v1.0-alpha1/binarystore/' . rawurlencode($storeName) . '/' . rawurlencode($fileName);
    }
}
