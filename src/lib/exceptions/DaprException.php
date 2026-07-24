<?php

declare(strict_types=1);


namespace Dapr\exceptions;

use Exception;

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

    public static function deserializeFromArray(array $array): DaprException
    {
        $backtrace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2);

        // TODO(#1) whitelist some exception types
        switch ($array['errorCode']) {
            default:
                $originalException = new DaprException(
                    $array['message'],
                    E_ERROR,
                    isset($array['inner']) ? self::deserializeFromArray($array['inner']) : null,
                );
                $originalException->daprErrorCode = $array['errorCode'];
                break;
        }

        $originalException->file = $array['file'] ?? $backtrace[1]['file'];
        $originalException->line = $array['line'] ?? $backtrace[1]['line'];

        return $originalException;
    }

    /**
     * @param Exception|null $exception
     *
     * @return array|null
     */
    public static function serializeToArray(null|Exception $exception): null|array
    {
        if ($exception === null || !$exception instanceof Exception) {
            return null;
        }

        return [
            'message' => $exception->getMessage(),
            'errorCode' => get_class($exception),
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
