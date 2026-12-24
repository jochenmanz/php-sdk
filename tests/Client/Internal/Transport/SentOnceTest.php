<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Internal\Transport;

use Dapr\Client\SidecarConfig;
use Dapr\Client\Internal\Transport\CurlTransport;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Await;
use Dapr\Exceptions\ConnectionFailed;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\SidecarUnavailable;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class SentOnceTest extends TestCase
{
    use \Dapr\Tests\Mocks\CleanDaprEnvironment;

    /** @var list<string> first lines of the requests that the sidecar has received */
    private array $received = [];

    /**
     * cURL repeats a request by itself when a connection that it uses again ends without a response.
     */
    #[TestWith(['POST', '/v1.0/publish/pubsub/orders'], 'publish')]
    #[TestWith(['PUT', '/actors/Counter/1/method/add'], 'actor method in the app')]
    #[TestWith(['PUT', '/v1.0/actors/Counter/1/method/add', '/dapr'], 'actor method behind a prefix of the endpoint')]
    public function testACallWithEffectsIsSentOnce(string $method, string $path, string $prefix = ''): void
    {
        try {
            $this->callAfterARead($method, $path, $prefix);
            self::fail('The call got no answer');
        } catch (SidecarUnavailable $failure) {
            self::assertNotInstanceOf(ConnectionFailed::class, $failure);
            if (defined('CURLOPT_PREREQFUNCTION')) { // since libcurl 7.80; before, the call has a connection of its own
                self::assertStringContainsString('Whether the call was executed is unknown', $failure->getMessage());
            }
        }
        self::assertSame(["GET {$prefix}/v1.0/metadata", "{$method} {$prefix}{$path}"], $this->received);
    }

    /**
     * The sidecar that has read the request is gone, so the repeat is refused, which looks like a request never sent.
     */
    public function testARequestLostWithTheSidecarIsNotReportedAsNeverSent(): void
    {
        try {
            $this->callAfterARead('DELETE', '/v1.0/state/store/key', isGone: true);
            self::fail('The call got no answer');
        } catch (SidecarUnavailable $failure) {
            self::assertNotInstanceOf(ConnectionFailed::class, $failure);
        }
        self::assertSame(['GET /v1.0/metadata', 'DELETE /v1.0/state/store/key'], $this->received);
    }

    /**
     * cURL asks before it sends a large body, and repeats the request without asking when the answer is 417.
     */
    public function testARefusedLargeBodyIsNotSentAgain(): void
    {
        $refusal = "HTTP/1.1 417 Expectation Failed\r\nContent-Length: 0\r\n\r\n";
        try {
            $this->callAfterARead('POST', '/v1.0/publish/pubsub/orders', '', str_repeat('x', 2 ** 20), $refusal);
            self::fail('The call was refused');
        } catch (DaprException) {
        }
        self::assertSame(['GET /v1.0/metadata', 'POST /v1.0/publish/pubsub/orders'], $this->received);
    }

    public function testAReadIsRepeated(): void
    {
        self::assertSame('ok', $this->callAfterARead('GET', '/v1.0/state/store/key'));
        self::assertCount(3, $this->received, 'The read used the kept connection, and cURL repeated it');
    }

    /**
     * The sidecar answers a read, takes the call and ends its connection, and answers whatever comes then.
     *
     * @param string $answer what the sidecar sends before it ends the connection
     * @param bool $isGone whether the sidecar ends with the connection
     */
    private function callAfterARead(
        string $method,
        string $path,
        string $prefix = '',
        string $body = '',
        string $answer = '',
        bool $isGone = false,
    ): string {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($listener);
        $port = substr((string) stream_socket_get_name($listener, false), strlen('127.0.0.1:'));
        $transport = new CurlTransport(new SidecarConfig("http://127.0.0.1:{$port}{$prefix}"), timeout: 10.0);

        return Concurrent::race(
            static function () use ($transport, $method, $path, $body): string {
                Await::response($transport, 'GET', '/v1.0/metadata');

                return (string) Await::response($transport, $method, $path, ['body' => $body])->getBody();
            },
            function () use ($listener, $answer, $isGone): never {
                $kept = $this->accept($listener);
                $this->answer($kept);
                $used = $this->next($kept, $listener);
                $this->read($used);
                if ($used !== $kept) {
                    fclose($kept); // so that whatever comes then arrives over a new connection
                }
                if ($isGone) {
                    fclose($listener);
                }
                fwrite($used, $answer);
                fclose($used);
                while (true) {
                    $isGone ? Concurrent::delay(0.01) : $this->answer($this->accept($listener));
                }
            },
        );
    }

    /**
     * @param resource $kept
     * @param resource $listener
     *
     * @return resource the connection over which the next request arrives
     */
    private function next($kept, $listener): mixed
    {
        while (true) {
            $ready = [$kept, $listener];
            $none = null;
            if (stream_select($ready, $none, $none, 0) > 0) {
                return in_array($kept, $ready, true) ? $kept : $this->accept($listener);
            }
            Concurrent::delay(0.002);
        }
    }

    /**
     * @param resource $listener
     *
     * @return resource
     */
    private function accept($listener): mixed
    {
        while (($connection = @stream_socket_accept($listener, 0.0)) === false) {
            Concurrent::delay(0.002);
        }
        stream_set_blocking($connection, false);

        return $connection;
    }

    /**
     * @param resource $connection
     */
    private function answer($connection): void
    {
        if ($this->read($connection)) {
            fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok");
        }
    }

    /**
     * @param resource $connection
     *
     * @return bool false when the client has closed the connection without a request
     */
    private function read($connection): bool
    {
        $request = '';
        while (!str_contains($request, "\r\n\r\n")) {
            Concurrent::delay(0.002);
            $request .= (string) fread($connection, 8192);
            if (feof($connection)) {
                return false;
            }
        }
        $this->received[] = substr($request, 0, (int) strpos($request, ' HTTP/'));

        return true;
    }
}
