<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use GuzzleHttp\Client;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

// @mago-expect lint:excessive-parameter-list — maps to Dapr crypto API headers
class CryptoHandler
{
    public function __construct(
        private Client $httpClient,
        private PromiseHandler $promiseHandler,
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
        return $this->encryptAsync(
            $storeName,
            $keyName,
            $data,
            $keyWrapAlgorithm,
            $cipher,
            $decryptionKeyName,
            $omitDecryptionKeyName,
        )->wait(true);
    }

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
            'dapr-key-name' => $keyName,
            'dapr-key-wrap-algorithm' => $keyWrapAlgorithm,
            'Content-Type' => 'application/octet-stream',
        ];

        if ($cipher !== null) {
            $headers['dapr-data-encryption-cipher'] = $cipher;
        }
        if ($omitDecryptionKeyName === true) {
            $headers['dapr-omit-decryption-key-name'] = 'true';
        } elseif ($decryptionKeyName !== null) {
            $headers['dapr-decryption-key-name'] = $decryptionKeyName;
        }

        return $this->promiseHandler->handle(
            $this->httpClient->putAsync('/v1.0-alpha1/crypto/' . rawurlencode($storeName) . '/encrypt', [
                'headers' => $headers,
                'body' => $data,
            ]),
            static fn(ResponseInterface $response): string => $response->getBody()->getContents(),
        );
    }

    public function decrypt(string $storeName, string $keyName, string $data): string
    {
        return $this->decryptAsync($storeName, $keyName, $data)->wait(true);
    }

    public function decryptAsync(string $storeName, string $keyName, string $data): PromiseInterface
    {
        return $this->promiseHandler->handle(
            $this->httpClient->putAsync('/v1.0-alpha1/crypto/' . rawurlencode($storeName) . '/decrypt', [
                'headers' => [
                    'dapr-key-name' => $keyName,
                    'Content-Type' => 'application/octet-stream',
                ],
                'body' => $data,
            ]),
            static fn(ResponseInterface $response): string => $response->getBody()->getContents(),
        );
    }
}
