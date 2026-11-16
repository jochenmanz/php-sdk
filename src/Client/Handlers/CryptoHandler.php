<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\Internal\PromiseHandler;
use Dapr\Client\Transport\SidecarTransport;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

// @mago-expect lint:excessive-parameter-list — maps to Dapr crypto API headers
class CryptoHandler
{
    public function __construct(
        private SidecarTransport $transport,
    ) {}

    public function encrypt(
        string $storeName,
        string $keyName,
        string $data,
        string $keyWrapAlgorithm,
        ?string $cipher = null,
        ?string $decryptionKeyName = null,
        ?bool $omitDecryptionKeyName = null,
    ): string {
        // @mago-expect lint:inline-variable-return — preserves the response transform's string type across wait().
        $encryptedData = $this->encryptAsync(
            $storeName,
            $keyName,
            $data,
            $keyWrapAlgorithm,
            $cipher,
            $decryptionKeyName,
            $omitDecryptionKeyName,
        )->wait(true);

        return $encryptedData;
    }

    /**
     * @return PromiseInterface<string>
     */
    public function encryptAsync(
        string $storeName,
        string $keyName,
        string $data,
        string $keyWrapAlgorithm,
        ?string $cipher = null,
        ?string $decryptionKeyName = null,
        ?bool $omitDecryptionKeyName = null,
    ): PromiseInterface {
        $headers = [
            ...self::encryptionHeaders(
                $keyName,
                $keyWrapAlgorithm,
                $cipher,
                $decryptionKeyName,
                $omitDecryptionKeyName,
            ),
            'Content-Type' => 'application/octet-stream',
        ];

        return PromiseHandler::handle(
            $this->transport->request('PUT', '/v1.0-alpha1/crypto/' . rawurlencode($storeName) . '/encrypt', [
                'headers' => $headers,
                'body' => $data,
            ]),
            static fn(ResponseInterface $response): string => $response->getBody()->getContents(),
        );
    }

    public function decrypt(string $storeName, string $keyName, string $data): string
    {
        // @mago-expect lint:inline-variable-return — preserves the response transform's string type across wait().
        $decryptedData = $this->decryptAsync($storeName, $keyName, $data)->wait(true);

        return $decryptedData;
    }

    /**
     * @return PromiseInterface<string>
     */
    public function decryptAsync(string $storeName, string $keyName, string $data): PromiseInterface
    {
        return PromiseHandler::handle(
            $this->transport->request('PUT', '/v1.0-alpha1/crypto/' . rawurlencode($storeName) . '/decrypt', [
                'headers' => [
                    'dapr-key-name' => $keyName,
                    'Content-Type' => 'application/octet-stream',
                ],
                'body' => $data,
            ]),
            static fn(ResponseInterface $response): string => $response->getBody()->getContents(),
        );
    }

    /**
     * Encrypts a stream without loading it into memory, like the JS SDK's streaming `encrypt()`: the body is sent as it
     * is read and the ciphertext comes back as a stream to copy where it belongs.
     *
     *     $sealed = $client->crypto->encryptStream('vault', 'app-key', Utils::streamFor(fopen('big.bin', 'r')), 'RSA');
     *     Utils::copyToStream($sealed, Utils::streamFor(fopen('big.bin.enc', 'w')));
     *
     * @throws \Dapr\Exceptions\DaprException when the sidecar refuses
     */
    // @mago-expect lint:excessive-parameter-list — mirrors encrypt(): the key, the algorithm and the optional cipher settings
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

        return $this->streamed('encrypt', $storeName, $headers, $data)->wait(true);
    }

    /**
     * Decrypts a stream without loading it into memory; the plaintext comes back as a stream.
     *
     * @throws \Dapr\Exceptions\DaprException when the sidecar refuses
     */
    public function decryptStream(string $storeName, string $keyName, StreamInterface $data): StreamInterface
    {
        return $this->streamed('decrypt', $storeName, ['dapr-key-name' => $keyName], $data)->wait(true);
    }

    /**
     * @param array<string, string> $headers
     *
     * @return PromiseInterface<StreamInterface>
     */
    private function streamed(
        string $operation,
        string $storeName,
        array $headers,
        StreamInterface $data,
    ): PromiseInterface {
        return PromiseHandler::handle(
            $this->transport->request('PUT', '/v1.0-alpha1/crypto/' . rawurlencode($storeName) . '/' . $operation, [
                'headers' => [...$headers, 'Content-Type' => 'application/octet-stream'],
                'body' => $data,
                'stream' => true,
            ]),
            static fn(ResponseInterface $response): StreamInterface => $response->getBody(),
        );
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
