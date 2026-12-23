<?php

declare(strict_types=1);

namespace Dapr\Mocks;

/**
 * Stream filter that replaces the first bytes it reads with the answer in its parameter, of any size. A socket pair holds
 * too little to have a large answer wait in it.
 */
final class BufferedPeer extends \php_user_filter
{
    #[\Override]
    public function filter($in, $out, &$consumed, bool $closing): int
    {
        while (($bucket = stream_bucket_make_writeable($in)) !== null) {
            $consumed += $bucket->datalen;
            $bucket->data = $this->params[0];
            $bucket->datalen = strlen($bucket->data);
            $this->params[0] = '';
            stream_bucket_append($out, $bucket);
        }

        return PSFS_PASS_ON;
    }
}
