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

    // @mago-expect lint:no-boolean-flag-parameter — Dapr API scrubPii is a bool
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
        return $this->converseAsync($componentName, $inputs, $contextId, $temperature, $scrubPii, $parameters, $metadata, $tools, $toolChoice)->wait(true);
    }

    // @mago-expect lint:no-boolean-flag-parameter — Dapr API scrubPii is a bool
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
            fn(ResponseInterface $response): array => JsonHelper::decode($response->getBody()->getContents()),
        );
    }
}
