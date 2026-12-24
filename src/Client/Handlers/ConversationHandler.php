<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\Conversation\ConversationMessage;
use Dapr\Client\Conversation\ConversationResponse;
use Dapr\Client\Handlers\Internal\JsonSchema;
use Dapr\Client\Handlers\Internal\RequestFields;
use Dapr\Client\Internal\PathSegment;
use Dapr\Client\Internal\ResponseJson;
use Dapr\Client\Internal\Transport\SidecarTransport;
use Dapr\Concurrency\Internal\Await;
use Dapr\Helpers\Internal\JsonHelper;
use Dapr\Helpers\Internal\MetadataValue;

/**
 * @experimental an alpha API of Dapr, which may change in any version
 */
// @mago-expect lint:excessive-parameter-list — maps to Dapr conversation API request body
final class ConversationHandler
{
    /**
     * @internal use the property of {@see \Dapr\Client\DaprClient}
     */
    public function __construct(
        private SidecarTransport $transport,
    ) {}

    /**
     * Sends messages to a language model.
     *
     * @param list<ConversationMessage>|list<array<string, mixed>> $inputs messages (wrapped as one input) or raw
     *                                                                         Dapr `inputs` arrays; mixing both throws
     * @param ?list<array{function: array{name: string, description?: string, parameters?: mixed}}> $tools functions that
     *        the model may call; `parameters` is their JSON schema
     * @param array<string, mixed> $parameters of the model
     * @param array<string, string|int|float|bool> $metadata
     * @param ?int $maxTokens limit for the answer. The finish reason of a cut-off answer depends on the component: `length` for
     *        OpenAI, `max_tokens` for Anthropic.
     * @param ?array<string, mixed> $responseFormat JSON schema that the answer has to follow, with a `type` at every level. Not
     *        every component can do this.
     */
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
        ?int $maxTokens = null,
        ?array $responseFormat = null,
    ): ConversationResponse {
        $messages = array_values(array_filter(
            $inputs,
            static fn(mixed $input): bool => $input instanceof ConversationMessage,
        ));
        if ($messages !== [] && count($messages) !== count($inputs)) {
            throw new \InvalidArgumentException(
                'converse() got ConversationMessage objects mixed with raw input arrays. Pass only messages, or only '
                . "raw inputs such as [['messages' => [...]]].",
            );
        }
        $body = [
            'inputs' => $messages === [] ? $inputs : [['messages' => $messages, 'scrubPii' => $scrubPii]],
            'scrubPii' => $scrubPii,
            ...RequestFields::optional('contextId', $contextId),
            ...RequestFields::optional('temperature', $temperature),
            ...RequestFields::nonEmpty('parameters', $parameters),
            ...($metadata === [] ? [] : ['metadata' => MetadataValue::map($metadata)]),
            ...RequestFields::optional('tools', JsonSchema::ofTools($tools)),
            ...RequestFields::optional('toolChoice', $toolChoice),
            ...RequestFields::optional('maxTokens', $maxTokens),
            ...RequestFields::optional('responseFormat', JsonSchema::withObjects($responseFormat)),
        ];

        $response = Await::response(
            $this->transport,
            'POST',
            '/v1.0-alpha2/conversation/' . PathSegment::encode($componentName, 'componentName') . '/converse',
            ['body' => JsonHelper::encode($body)],
        );

        return ConversationResponse::fromArray(ResponseJson::decode($response, 'a JSON object'));
    }
}
