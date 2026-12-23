<?php

declare(strict_types=1);

namespace Dapr\AppCallback\Internal;

use Dapr\Helpers\Internal\JsonHelper;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;

/**
 * @internal
 */
final class JsonResponses
{
    private const array HEADERS = ['Content-Type' => 'application/json'];

    private function __construct() {}

    public static function empty(int $status = 200): ResponseInterface
    {
        return new Response($status);
    }

    public static function json(mixed $data): ResponseInterface
    {
        return new Response(200, self::HEADERS, JsonHelper::encode($data));
    }

    /**
     * @param array<string, string> $headers
     */
    public static function error(
        int $status,
        string $errorCode,
        string $message,
        array $headers = [],
    ): ResponseInterface {
        $json = json_encode(
            ['errorCode' => $errorCode, 'message' => $message],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
        );

        return new Response($status, [...self::HEADERS, ...$headers], $json);
    }
}
