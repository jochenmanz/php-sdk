<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Grpc\GrpcStatus;
use Dapr\Grpc\Internal\AnyValue;
use Dapr\Grpc\Internal\Codec;
use Dapr\Helpers\JsonHelper;
use Dapr\Worker\Internal\AppRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * One call of an actor stream, translated into the HTTP callback that the app handler expects, and its response back.
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity — one small branch per kind of call
final readonly class StreamedCall
{
    /** Response field for each kind of call. */
    private const array ANSWERS = [
        'invoke_request' => 'invoke_response',
        'reminder_request' => 'reminder_response',
        'timer_request' => 'timer_response',
        'deactivate_request' => 'deactivate_response',
    ];

    private function __construct(
        private string $id,
        private string $kind,
        public ServerRequestInterface $request,
    ) {}

    /**
     * @param array<string, array<string, mixed>> $message a decoded `SubscribeActorEventsResponseAlpha1`
     *
     * @return self|null null for the confirmation of the registration
     */
    public static function fromMessage(array $message): ?self
    {
        $kind = array_find_key(self::ANSWERS, static fn(string $_, string $kind): bool => array_key_exists(
            $kind,
            $message,
        ));
        if ($kind === null) {
            return null;
        }
        /** @var array{
         *     id: string,
         *     actor_type: string,
         *     actor_id: string,
         *     method?: string,
         *     name?: string,
         *     due_time?: string,
         *     period?: string,
         *     callback?: string,
         *     data?: string|array{type_url: string, value: string},
         *     metadata?: array<string, string>,
         * } $call
         */
        $call = $message[$kind];
        $actor = '/actors/' . rawurlencode($call['actor_type']) . '/' . rawurlencode($call['actor_id']);
        $name = rawurlencode($call['method'] ?? $call['name'] ?? '');
        $data = $call['data'] ?? '';

        return new self($call['id'], $kind, AppRequest::create(
            $kind === 'deactivate_request' ? 'DELETE' : 'PUT',
            $actor . match ($kind) {
                'invoke_request' => "/method/{$name}",
                'reminder_request' => "/method/remind/{$name}",
                'timer_request' => "/method/timer/{$name}",
                default => '',
            },
            ['content-type' => 'application/json', ...array_change_key_case($call['metadata'] ?? [])],
            match ($kind) {
                'reminder_request', 'timer_request' => self::schedule($call, $data),
                default => is_string($data) ? $data : '',
            },
        ));
    }

    /**
     * @return array<string, array<string, mixed>> a `SubscribeActorEventsRequestAlpha1`
     */
    public function answer(ResponseInterface $response): array
    {
        $status = $response->getStatusCode();
        $body = (string) $response->getBody();
        if ($status < 200 || $status >= 300) {
            return ['request_failed' => [
                'id' => $this->id,
                'code' => self::codeOf($status)->value,
                'message' => $body,
            ]];
        }

        return [
            self::ANSWERS[$this->kind] => [
                'id' => $this->id,
                ...(
                    $this->kind === 'invoke_request'
                        ? ['data' => $body, 'metadata' => ['content-type' => $response->getHeaderLine('Content-Type')]]
                        : []
                ),
            ],
        ];
    }

    /**
     * @param array{due_time?: string, period?: string, callback?: string, ...} $call
     * @param string|array{type_url: string, value: string} $data
     */
    private static function schedule(array $call, string|array $data): string
    {
        return JsonHelper::encode(array_filter(
            [
                'data' => is_array($data) ? self::payload($data) : null,
                'dueTime' => $call['due_time'] ?? '',
                'period' => $call['period'] ?? '',
                'callback' => $call['callback'] ?? '',
            ],
            static fn(mixed $value): bool => $value !== null && $value !== '',
        ));
    }

    /**
     * @param array{type_url: string, value: string} $data
     */
    private static function payload(array $data): mixed
    {
        // Dapr keeps the JSON of a timer or reminder as bytes. Without a type, they are read as JSON again.
        return AnyValue::decode(
            str_ends_with($data['type_url'], '/google.protobuf.BytesValue')
                ? ['type_url' => '', 'value' => (string) new Codec()->decode('BytesValue', $data['value'])['value']]
                : $data,
        );
    }

    private static function codeOf(int $status): GrpcStatus
    {
        return match ($status) {
            400 => GrpcStatus::INVALID_ARGUMENT,
            401 => GrpcStatus::UNAUTHENTICATED,
            404 => GrpcStatus::NOT_FOUND,
            502, 503, 504 => GrpcStatus::UNAVAILABLE,
            default => GrpcStatus::INTERNAL,
        };
    }
}
