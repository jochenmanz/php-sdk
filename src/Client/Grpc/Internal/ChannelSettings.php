<?php

declare(strict_types=1);

namespace Dapr\Client\Grpc\Internal;

use Grpc\ChannelCredentials;

/** @internal */
final class ChannelSettings
{
    public static function target(string $host, string $port): string
    {
        if (str_contains($host, ':') && !str_starts_with($host, '[')) {
            $host = '[' . $host . ']';
        }

        return $host . ':' . $port;
    }

    public static function credentials(bool $tls): ?ChannelCredentials
    {
        return $tls ? ChannelCredentials::createSsl() : ChannelCredentials::createInsecure();
    }
}
