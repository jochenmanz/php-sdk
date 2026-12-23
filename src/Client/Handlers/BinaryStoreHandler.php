<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\Internal\PathSegment;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Concurrency\Internal\Await;
use Dapr\Tracing\Internal\CurrentTrace;
use Psr\Http\Message\StreamInterface;

/** Dapr 1.19 binary store API (alpha1). File bodies are raw bytes. */
class BinaryStoreHandler
{
    public function __construct(
        private SidecarTransport $transport,
    ) {}

    /**
     * Stores a file. Sending a stream blocks instead of suspending.
     *
     * @param bool $overwrite replaces an existing file, which is an error otherwise
     */
    // @mago-expect lint:no-boolean-flag-parameter — matches the binary store's overwrite option.
    public function set(
        string $storeName,
        string $fileName,
        string|StreamInterface $data,
        bool $overwrite = false,
    ): void {
        $request = $this->transport->request(
            $overwrite ? 'PUT' : 'POST',
            self::path($storeName, $fileName),
            CurrentTrace::onto([
                'headers' => ['Content-Type' => 'application/octet-stream'],
                'body' => $data,
            ]),
        );
        // Block when sending a caller-owned stream so the calling task cannot resume while cURL reads it.
        $data instanceof StreamInterface ? $request->wait() : Await::on($request, $this->transport);
    }

    /**
     * Reads a whole file into memory; use {@see getStream()} for large files.
     */
    public function get(string $storeName, string $fileName): string
    {
        return Await::response($this->transport, 'GET', self::path($storeName, $fileName))->getBody()->getContents();
    }

    /**
     * Returns a response stream that the caller must close after reading.
     *
     * Blocks until response headers arrive instead of suspending: callers drain the stream outside the scheduler,
     * and a sibling task running meanwhile could end up waiting on a server that is still writing this body.
     */
    public function getStream(string $storeName, string $fileName): StreamInterface
    {
        return $this->transport
            ->request(
                'GET',
                self::path($storeName, $fileName),
                CurrentTrace::onto([
                    'stream' => true,
                ]),
            )
            ->wait()
            ->getBody();
    }

    /**
     * Deletes a file.
     */
    public function delete(string $storeName, string $fileName): void
    {
        Await::response($this->transport, 'DELETE', self::path($storeName, $fileName));
    }

    private static function path(string $storeName, string $fileName): string
    {
        return (
            '/v1.0-alpha1/binarystore/'
            . PathSegment::encode($storeName, 'storeName')
            . '/'
            . PathSegment::encode($fileName, 'fileName')
        );
    }
}
