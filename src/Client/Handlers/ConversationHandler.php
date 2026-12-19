<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\Conversation\ConversationMessage;
use Dapr\Client\Conversation\ConversationResponse;
use Dapr\Client\Handlers\Internal\RequestFields;
use Dapr\Client\Internal\PathSegment;
use Dapr\Client\Internal\PromiseHandler;
use Dapr\Client\Internal\ResponseJson;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Concurrency\Await;
use Dapr\Exceptions\MalformedResponse;
use Dapr\Helpers\JsonHelper;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;

// @mago-expect lint:excessive-parameter-list — maps to Dapr conversation API request body
class ConversationHandler
{
    public function __construct(
        private SidecarTransport $transport,
    ) {}

    /**
     * Sends messages to a conversation (LLM) component:
     *
     *     $reply = $client->conversation->converse('openai', [
     *         ConversationMessage::system('Answer in one sentence.'),
     *         ConversationMessage::user('What is Dapr?'),
     *     ]);
     *     echo $reply->text();
     *
     * @param list<ConversationMessage>|list<array<array-key, mixed>> $inputs messages, sent as one input; or the raw
     *                                                                         `inputs` objects of the Dapr API (not
     *                                                                         both: mixing them throws)
     * @param ?array<array-key, mixed> $tools tool definitions, as the Dapr API takes them
     * @param array<array-key, mixed> $parameters provider-specific parameters
     * @param array<array-key, mixed> $metadata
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
    ): ConversationResponse {
        return Await::on(
            $this->converseRequest(
                $componentName,
                $inputs,
                $contextId,
                $temperature,
                $scrubPii,
                $parameters,
                $metadata,
                $tools,
                $toolChoice,
            ),
            $this->transport,
        );
    }

    /**
     * @param list<ConversationMessage|array<array-key, mixed>> $inputs
     * @param ?array<array-key, mixed> $tools
     * @param array<array-key, mixed> $parameters
     * @param array<array-key, mixed> $metadata
     *
     * @return PromiseInterface<ConversationResponse>
     */
    private function converseRequest(
        string $componentName,
        array $inputs,
        ?string $contextId,
        ?float $temperature,
        bool $scrubPii,
        array $parameters,
        array $metadata,
        ?array $tools,
        ?string $toolChoice,
    ): PromiseInterface {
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
            ...($metadata === [] ? [] : ['metadata' => \Dapr\Helpers\MetadataValue::map($metadata)]),
            ...RequestFields::optional('tools', $tools),
            ...RequestFields::optional('toolChoice', $toolChoice),
        ];

        return PromiseHandler::handle(
            $this->transport->request(
                'POST',
                '/v1.0-alpha2/conversation/' . PathSegment::encode($componentName, 'componentName') . '/converse',
                [
                    'body' => JsonHelper::encode($body),
                ],
            ),
            static function (ResponseInterface $response): ConversationResponse {
                $body = $response->getBody()->getContents();
                // @mago-expect analysis:mixed-assignment — JsonHelper exposes mixed JSON values, which are narrowed immediately below.
                $decoded = ResponseJson::parse($response, $body, 'a JSON object');
                if (!is_array($decoded)) {
                    throw MalformedResponse::expected('a JSON object', $response, $body);
                }

                return ConversationResponse::fromArray($decoded);
            },
        );
    }
}
