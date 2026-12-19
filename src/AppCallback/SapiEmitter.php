<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

use Psr\Http\Message\ResponseInterface;
use RuntimeException;

use function headers_sent;
use function ob_get_length;
use function ob_get_level;
use function sprintf;
use function ucwords;

/**
 * Emits a PSR-7 response to the PHP SAPI (web server).
 *
 * Opt-in host utility: it touches the SAPI only when {@see self::emit()} is called.
 */
class SapiEmitter
{
    /**
     * @throws RuntimeException If headers have already been sent.
     */
    public function emit(ResponseInterface $response): void
    {
        $this->assertNoPreviousOutput();
        $this->emitHeaders($response);
        $this->emitStatusLine($response);
        $this->emitBody($response);
    }

    private function assertNoPreviousOutput(): void
    {
        $filename = '';
        $line = 0;
        if (headers_sent($filename, $line)) {
            throw new RuntimeException(sprintf(
                'Unable to emit response — headers already sent in %s on line %d.',
                $filename,
                $line,
            ));
        }

        if (ob_get_level() > 0 && (int) ob_get_length() > 0) {
            throw new RuntimeException('Unable to emit response — output buffer has content.');
        }
    }

    private function emitStatusLine(ResponseInterface $response): void
    {
        $reason = $response->getReasonPhrase();
        header(
            sprintf(
                'HTTP/%s %d%s',
                $response->getProtocolVersion(),
                $response->getStatusCode(),
                $reason ? ' ' . $reason : '',
            ),
            true,
            $response->getStatusCode(),
        );
    }

    private function emitHeaders(ResponseInterface $response): void
    {
        $status = $response->getStatusCode();

        foreach ($response->getHeaders() as $name => $values) {
            $canonical = ucwords((string) $name, '-');
            $first = $canonical !== 'Set-Cookie';
            foreach ($values as $value) {
                header(sprintf('%s: %s', $canonical, $value), $first, $status);
                $first = false;
            }
        }
    }

    private function emitBody(ResponseInterface $response): void
    {
        echo (string) $response->getBody();
    }
}
