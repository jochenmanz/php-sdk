<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Grpc\Internal\AnyValue;
use Dapr\Grpc\Internal\Codec;
use Dapr\Grpc\Internal\GrpcStatus;
use Dapr\Helpers\Internal\JsonHelper;
use Dapr\Worker\Internal\AppRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * One call of an actor stream, translated into the HTTP callback that the app handler expects, and its response back.
 *
 * @phpstan-type Call array{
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
 * }
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity — one small branch per kind of call
final readonly class StreamedCall
{
    /** Metadata that the caller must not decide: where and how the request is sent, and who sends it. */
    private const array REFUSED_HEADERS = [
        'connection',
        'content-length',
        'dapr-api-token',
        'expect',
        'host',
        'keep-alive',
        'proxy-authenticate',
        'proxy-authorization',
        'proxy-connection',
        'te',
        'trailer',
        'transfer-encoding',
        'upgrade',
    ];

    /** Response field for each kind of call. */
    private const array ANSWERS = [
        'invoke_request' => 'invoke_response',
        'reminder_request' => 'reminder_response',
        'timer_request' => 'timer_response',
        'deactivate_request' => 'deactivate_response',
    ];

    /**
     * @param Call $call
     */
    private function __construct(
        private string $kind,
        private array $call,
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
        /** @var Call $call */
        $call = $message[$kind];

        return new self($kind, $call);
    }

    public function describe(): string
    {
        return "{$this->kind} for {$this->call['actor_type']} {$this->call['actor_id']}";
    }

    public function toRequest(): ServerRequestInterface
    {
        $actor = '/actors/' . rawurlencode($this->call['actor_type']) . '/' . rawurlencode($this->call['actor_id']);
        $name = rawurlencode($this->call['method'] ?? $this->call['name'] ?? '');
        $data = $this->call['data'] ?? '';

        return AppRequest::create(
            $this->kind === 'deactivate_request' ? 'DELETE' : 'PUT',
            $actor . match ($this->kind) {
                'invoke_request' => "/method/{$name}",
                'reminder_request' => "/method/remind/{$name}",
                'timer_request' => "/method/timer/{$name}",
                default => '',
            },
            ['content-type' => 'application/json', ...self::headers($this->call['metadata'] ?? [])],
            match ($this->kind) {
                'reminder_request', 'timer_request' => self::schedule($this->call, $data),
                default => is_string($data) ? $data : '',
            },
        );
    }

    /**
     * Callers over gRPC may pass metadata that is not allowed in an HTTP header, or not theirs to set. It is left out.
     *
     * @param array<string, string> $metadata
     *
     * @return array<string, string>
     */
    private static function headers(array $metadata): array
    {
        return array_change_key_case(array_filter(
            $metadata,
            static fn(string $value, int|string $name): bool => (
                !in_array(strtolower((string) $name), self::REFUSED_HEADERS, true)
                && preg_match('/^[a-z0-9!#$%&\'*+.^_`|~-]+$/iD', (string) $name) === 1
                && preg_match('/^[\x20-\x7E\x80-\xFF\t]*$/D', $value) === 1
            ),
            ARRAY_FILTER_USE_BOTH,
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
                'id' => $this->call['id'],
                'code' => self::codeOf($status)->value,
                'message' => mb_scrub($body, 'UTF-8'),
            ]];
        }

        return [
            self::ANSWERS[$this->kind] => [
                'id' => $this->call['id'],
                ...(
                    $this->kind === 'invoke_request'
                        ? [
                            'data' => $body,
                            'metadata' => ['content-type' => mb_scrub(
                                $response->getHeaderLine('Content-Type'),
                                'UTF-8',
                            )],
                        ]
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
