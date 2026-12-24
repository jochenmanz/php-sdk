<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\Internal\PathSegment;
use Dapr\Client\Internal\Transport\SidecarTransport;
use Dapr\Concurrency\Internal\Await;
use Dapr\Exceptions\DaprException;
use Dapr\Tracing\Internal\TracedCall;
use Psr\Http\Message\StreamInterface;

/**
 * @experimental an alpha API of Dapr, which may change in any version
 */
// @mago-expect lint:excessive-parameter-list — maps to Dapr crypto API headers
final class CryptoHandler
{
    /**
     * @internal use the property of {@see \Dapr\Client\DaprClient}
     */
    public function __construct(
        private SidecarTransport $transport,
    ) {}

    /**
     * Encrypts data in memory; use {@see encryptStream()} for large files.
     *
     * @param string $keyWrapAlgorithm algorithm that wraps the data key, such as `A256KW` or `RSA-OAEP-256`
     * @param ?string $cipher `aes-gcm` or `chacha20-poly1305`; the sidecar's default when omitted
     * @param ?string $decryptionKeyName key named in the encrypted document when it differs from `$keyName`
     * @param ?bool $omitDecryptionKeyName leaves the key name out of the encrypted document, so that decrypting
     *                                     requires passing it
     *
     * @throws DaprException when the sidecar rejects the request
     */
    public function encrypt(
        string $storeName,
        string $keyName,
        string $data,
        string $keyWrapAlgorithm,
        ?string $cipher = null,
        ?string $decryptionKeyName = null,
        ?bool $omitDecryptionKeyName = null,
    ): string {
        $headers = self::encryptionHeaders(
            $keyName,
            $keyWrapAlgorithm,
            $cipher,
            $decryptionKeyName,
            $omitDecryptionKeyName,
        );

        return $this->buffered('encrypt', $storeName, $data, $headers);
    }

    /**
     * Decrypts data that {@see encrypt()} or {@see encryptStream()} produced.
     *
     * @throws DaprException when the sidecar rejects the request
     */
    public function decrypt(string $storeName, string $keyName, string $data): string
    {
        return $this->buffered('decrypt', $storeName, $data, ['dapr-key-name' => $keyName]);
    }

    /**
     * Encrypts a stream without buffering it in memory; see {@see encrypt()} for the parameters.
     *
     * Blocks until response headers arrive instead of suspending: callers read the stream outside the scheduler,
     * and a sibling task running meanwhile could end up waiting on a server that is still writing this response.
     *
     * @throws DaprException when the sidecar rejects the request
     */
    // @mago-expect lint:excessive-parameter-list — mirrors encrypt(): key, algorithm, and optional cipher settings
    public function encryptStream(
        string $storeName,
        string $keyName,
        StreamInterface $data,
        string $keyWrapAlgorithm,
        ?string $cipher = null,
        ?string $decryptionKeyName = null,
        ?bool $omitDecryptionKeyName = null,
    ): StreamInterface {
        $headers = self::encryptionHeaders(
            $keyName,
            $keyWrapAlgorithm,
            $cipher,
            $decryptionKeyName,
            $omitDecryptionKeyName,
        );

        return $this->streamed('encrypt', $storeName, $data, $headers);
    }

    /**
     * Decrypts a stream without buffering it in memory. Like {@see encryptStream()}, blocks until response headers
     * arrive instead of suspending.
     *
     * @throws DaprException when the sidecar rejects the request
     */
    public function decryptStream(string $storeName, string $keyName, StreamInterface $data): StreamInterface
    {
        return $this->streamed('decrypt', $storeName, $data, ['dapr-key-name' => $keyName]);
    }

    /**
     * @param array<string, string> $headers
     */
    private function buffered(string $operation, string $storeName, string $data, array $headers): string
    {
        $response = Await::response($this->transport, 'PUT', self::path($operation, $storeName), [
            'headers' => [...$headers, 'Content-Type' => 'application/octet-stream'],
            'body' => $data,
        ]);

        return $response->getBody()->getContents();
    }

    /**
     * @param array<string, string> $headers
     */
    private function streamed(
        string $operation,
        string $storeName,
        StreamInterface $data,
        array $headers,
    ): StreamInterface {
        $request = TracedCall::send($this->transport, 'PUT', self::path($operation, $storeName), [
            'headers' => [...$headers, 'Content-Type' => 'application/octet-stream'],
            'body' => $data,
            'stream' => true,
        ]);

        return $request->wait()->getBody();
    }

    private static function path(string $operation, string $storeName): string
    {
        return '/v1.0-alpha1/crypto/' . PathSegment::encode($storeName, 'storeName') . '/' . $operation;
    }

    /**
     * @return array<string, string>
     */
    private static function encryptionHeaders(
        string $keyName,
        string $keyWrapAlgorithm,
        ?string $cipher,
        ?string $decryptionKeyName,
        ?bool $omitDecryptionKeyName,
    ): array {
        $headers = ['dapr-key-name' => $keyName, 'dapr-key-wrap-algorithm' => $keyWrapAlgorithm];
        if ($cipher !== null) {
            $headers['dapr-data-encryption-cipher'] = $cipher;
        }
        if ($omitDecryptionKeyName === true) {
            $headers['dapr-omit-decryption-key-name'] = 'true';
        }
        if ($omitDecryptionKeyName !== true && $decryptionKeyName !== null) {
            $headers['dapr-decryption-key-name'] = $decryptionKeyName;
        }

        return $headers;
    }
}
