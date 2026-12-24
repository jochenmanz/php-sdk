<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers;

use Dapr\Client\BindingResponse;
use Dapr\Client\Internal\PathSegment;
use Dapr\Client\Internal\Transport\SidecarTransport;
use Dapr\Concurrency\Internal\Await;
use Dapr\Helpers\Internal\Hydrator;
use Dapr\Helpers\Internal\JsonHelper;
use Dapr\Helpers\Internal\MetadataValue;

final class BindingHandler
{
    /**
     * @internal use the property of {@see \Dapr\Client\DaprClient}
     */
    public function __construct(
        private SidecarTransport $transport,
    ) {}

    /**
     * Invokes an output binding.
     *
     * @template T of object
     *
     * @param string $operation operation of the component, such as `create`, `get` or `list`
     * @param array<string, string|int|float|bool> $metadata settings of the operation, sent as strings (`true` becomes
     *                                                       `'true'`)
     * @param class-string<T>|'mixed'|'array'|'string'|'int'|'float'|'bool' $as type of the response. `mixed` gives decoded
     *        JSON, or the body as a string when it is not JSON. An empty body gives `null`.
     *
     * @return BindingResponse<($as is 'mixed' ? mixed : ($as is 'array' ? array<array-key, mixed>|null : ($as is 'string' ? string|null : ($as is 'int' ? int|null : ($as is 'float' ? float|null : ($as is 'bool' ? bool|null : T|null))))))>
     *
     * @throws \InvalidArgumentException when the response does not fit `$as`
     */
    public function send(
        string $bindingName,
        string $operation,
        ?string $data = null,
        array $metadata = [],
        string $as = 'mixed',
    ): BindingResponse {
        $response = Await::response(
            $this->transport,
            'PUT',
            '/v1.0/bindings/' . PathSegment::encode($bindingName, 'bindingName'),
            [
                'body' => JsonHelper::encode([
                    'data' => $data,
                    // Sidecar expects metadata as a string map; object cast ensures empty maps encode as `{}`.
                    'metadata' => MetadataValue::map($metadata),
                    'operation' => $operation,
                ]),
            ],
        );
        $body = $response->getBody()->getContents();
        $contentType = strtolower($response->getHeaderLine('Content-Type'));

        // Empty responses (204 or empty 200) yield null; non-JSON payloads are returned verbatim.
        return new BindingResponse(
            Hydrator::hydrate($as, match (true) {
                $body === '' => null,
                $contentType !== '' && !str_contains($contentType, 'json') => $body,
                default => self::decoded($body),
            }),
            $response->getHeaders(),
        );
    }

    /**
     * Binding responses depend on the backing component, and the sidecar may label plain text as JSON; return
     * non-JSON bodies verbatim.
     */
    private static function decoded(string $body): mixed
    {
        try {
            return JsonHelper::decode($body);
        } catch (\JsonException) {
            return $body;
        }
    }
}
