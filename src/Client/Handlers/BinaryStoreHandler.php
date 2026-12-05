<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\Internal\PromiseHandler;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Concurrency\Await;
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
        Await::on($this->setRequest($storeName, $fileName, $data, $overwrite), $this->transport);
    }

    /** @return PromiseInterface<null> */
    // @mago-expect lint:no-boolean-flag-parameter — matches the binary store's overwrite option.
    private function setRequest(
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
        return Await::on($this->getRequest($storeName, $fileName), $this->transport);
    }

    /** @return PromiseInterface<string> */
    private function getRequest(string $storeName, string $fileName): PromiseInterface
    {
        return PromiseHandler::handle(
            $this->transport->request('GET', self::path($storeName, $fileName)),
            static fn(ResponseInterface $response): string => $response->getBody()->getContents(),
        );
    }

    /** The caller owns the returned stream and should close it after reading. */
    public function getStream(string $storeName, string $fileName): StreamInterface
    {
        return Await::on($this->getStreamRequest($storeName, $fileName), $this->transport);
    }

    /** @return PromiseInterface<StreamInterface> */
    private function getStreamRequest(string $storeName, string $fileName): PromiseInterface
    {
        return PromiseHandler::handle(
            $this->transport->request('GET', self::path($storeName, $fileName), ['stream' => true]),
            static fn(ResponseInterface $response): StreamInterface => $response->getBody(),
        );
    }

    public function delete(string $storeName, string $fileName): void
    {
        Await::on($this->deleteRequest($storeName, $fileName), $this->transport);
    }

    /** @return PromiseInterface<null> */
    private function deleteRequest(string $storeName, string $fileName): PromiseInterface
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
