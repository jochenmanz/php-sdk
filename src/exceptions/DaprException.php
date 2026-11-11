<?php

declare(strict_types=1);

namespace Dapr\exceptions;

use Exception;
use Throwable;

/**
 * Class DaprException
 *
 * A generic exception
 *
 * @package Dapr\exceptions
 * @codeCoverageIgnore via integration tests
 */
class DaprException extends Exception
{
    public string $daprErrorCode;

    /**
     * @param array<array-key, mixed> $array
     */
    public static function deserializeFromArray(array $array): DaprException
    {
        $backtrace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2);
        /** @var array{file: string, line: int} $caller */
        $caller = $backtrace[1];
        /** @var string $errorCode */
        $errorCode = $array['errorCode'];
        /** @var string $message */
        $message = $array['message'];
        /** @var array<array-key, mixed>|null $inner */
        $inner = $array['inner'] ?? null;
        /** @var string $file */
        $file = $array['file'] ?? $caller['file'];
        /** @var int $line */
        $line = $array['line'] ?? $caller['line'];

        // TODO(#1) whitelist some exception types
        switch ($errorCode) {
            default:
                $originalException = new DaprException(
                    $message,
                    E_ERROR,
                    $inner !== null ? self::deserializeFromArray($inner) : null,
                );
                $originalException->daprErrorCode = $errorCode;
                break;
        }

        $originalException->file = $file;
        $originalException->line = $line;

        return $originalException;
    }

    /**
     * @param Throwable|null $exception
     *
     * @return array{message: string, errorCode: class-string, file: string, line: int, inner: array|null}|null
     */
    public static function serializeToArray(?Throwable $exception): ?array
    {
        if ($exception === null) {
            return null;
        }

        return [
            'message' => $exception->getMessage(),
            'errorCode' => $exception::class,
            'file' => $exception->getFile(),
            'line' => $exception->getLine(),
            'inner' => self::serializeToArray($exception->getPrevious()),
        ];
    }

    public function getDaprErrorCode(): string
    {
        return $this->daprErrorCode;
    }
}
