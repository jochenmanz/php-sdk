<?php

declare(strict_types=1);

namespace Dapr\Mocks;

/**
 * Stream filter that sends more to the socket each time it is read, so that a read never finds it empty. It stops after
 * {@see LAST_READ} reads, so that a reader without a limit ends too.
 */
final class EndlessPeer extends \php_user_filter
{
    public const int LAST_READ = 4_000;

    #[\Override]
    public function filter($in, $out, &$consumed, bool $closing): int
    {
        while (($bucket = stream_bucket_make_writeable($in)) !== null) {
            $consumed += $bucket->datalen;
            stream_bucket_append($out, $bucket);
        }
        if (++$this->params['reads'] < self::LAST_READ) {
            fwrite($this->params['peer'], str_repeat('x', 8192));
        }

        return PSFS_PASS_ON;
    }
}
