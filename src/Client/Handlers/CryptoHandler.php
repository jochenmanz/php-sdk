<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\Internal\PathSegment;
use Dapr\Client\Internal\PromiseHandler;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Concurrency\Await;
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
        return Await::on(
            $this->encryptRequest(
                $storeName,
                $keyName,
                $data,
                $keyWrapAlgorithm,
                $cipher,
                $decryptionKeyName,
                $omitDecryptionKeyName,
            ),
            $this->transport,
        );
    }

    /**
     * @return PromiseInterface<string>
     */
    private function encryptRequest(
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
            $this->transport->request(
                'PUT',
                '/v1.0-alpha1/crypto/' . PathSegment::encode($storeName, 'storeName') . '/encrypt',
                [
                    'headers' => $headers,
                    'body' => $data,
                ],
            ),
            static fn(ResponseInterface $response): string => $response->getBody()->getContents(),
        );
    }

    public function decrypt(string $storeName, string $keyName, string $data): string
    {
        return Await::on($this->decryptRequest($storeName, $keyName, $data), $this->transport);
    }

    /**
     * @return PromiseInterface<string>
     */
    private function decryptRequest(string $storeName, string $keyName, string $data): PromiseInterface
    {
        return PromiseHandler::handle(
            $this->transport->request(
                'PUT',
                '/v1.0-alpha1/crypto/' . PathSegment::encode($storeName, 'storeName') . '/decrypt',
                [
                    'headers' => [
                        'dapr-key-name' => $keyName,
                        'Content-Type' => 'application/octet-stream',
                    ],
                    'body' => $data,
                ],
            ),
            static fn(ResponseInterface $response): string => $response->getBody()->getContents(),
        );
    }

    /**
     * Encrypts a stream without loading it into memory: the body is sent as it
     * is read and the ciphertext comes back as a stream to copy where it belongs.
     *
     * The call waits for the response to start instead of suspending the task: the caller reads the stream outside the
     * scheduler, and a sibling task that ran meanwhile could wait for a server still busy writing this response.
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

        return $this->streamed('encrypt', $storeName, $headers, $data)->wait();
    }

    /**
     * Decrypts a stream without loading it into memory; the plaintext comes back as a stream. Like
     * {@see encryptStream()}, it waits for the response to start instead of suspending the task.
     *
     * @throws \Dapr\Exceptions\DaprException when the sidecar refuses
     */
    public function decryptStream(string $storeName, string $keyName, StreamInterface $data): StreamInterface
    {
        return $this->streamed('decrypt', $storeName, ['dapr-key-name' => $keyName], $data)->wait();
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
            $this->transport->request(
                'PUT',
                '/v1.0-alpha1/crypto/' . PathSegment::encode($storeName, 'storeName') . '/' . $operation,
                [
                    'headers' => [...$headers, 'Content-Type' => 'application/octet-stream'],
                    'body' => $data,
                    'stream' => true,
                ],
            ),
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
