<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Helpers\JsonHelper;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

// @mago-expect lint:excessive-parameter-list — maps to Dapr conversation API request body
class ConversationHandler
{
    public function __construct(
        private Client $httpClient,
        private PromiseHandler $promiseHandler,
    ) {}

    public function converse(
        string $componentName,
        array $inputs,
        ?string $contextId = null,
        ?float $temperature = null,
        bool $scrubPii = false,
        array $parameters = [],
        array $metadata = [],
        ?array $tools = null,
        ?string $toolChoice = null,
    ): array {
        // @mago-expect analysis:mixed-return-statement — PromiseInterface has no result type; the response transform returns an array.
        return $this->converseAsync(
            $componentName,
            $inputs,
            $contextId,
            $temperature,
            $scrubPii,
            $parameters,
            $metadata,
            $tools,
            $toolChoice,
        )->wait(true);
    }

    public function converseAsync(
        string $componentName,
        array $inputs,
        ?string $contextId = null,
        ?float $temperature = null,
        bool $scrubPii = false,
        array $parameters = [],
        array $metadata = [],
        ?array $tools = null,
        ?string $toolChoice = null,
    ): PromiseInterface {
        $body = [
            'inputs' => $inputs,
            'scrubPii' => $scrubPii,
        ];

        if ($contextId !== null) {
            $body['contextId'] = $contextId;
        }
        if ($temperature !== null) {
            $body['temperature'] = $temperature;
        }
        if ($parameters !== []) {
            $body['parameters'] = $parameters;
        }
        if ($metadata !== []) {
            $body['metadata'] = $metadata;
        }
        if ($tools !== null) {
            $body['tools'] = $tools;
        }
        if ($toolChoice !== null) {
            $body['toolChoice'] = $toolChoice;
        }

        return $this->promiseHandler->handle(
            $this->httpClient->postAsync('/v1.0-alpha2/conversation/' . rawurlencode($componentName) . '/converse', [
                'body' => JsonHelper::encode($body),
            ]),
            static function (ResponseInterface $response): array {
                // @mago-expect analysis:mixed-assignment — JsonHelper exposes mixed JSON values, which are narrowed immediately below.
                $decoded = JsonHelper::decode($response->getBody()->getContents());
                if (!is_array($decoded)) {
                    throw new \TypeError('Decoded conversation response must be an array.');
                }

                return $decoded;
            },
        );
    }
}
