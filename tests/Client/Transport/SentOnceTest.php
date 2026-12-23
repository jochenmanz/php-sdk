<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Transport;

use Dapr\Client\SidecarConfig;
use Dapr\Client\Transport\CurlTransport;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Await;
use Dapr\Exceptions\ConnectionFailed;
use Dapr\Exceptions\SidecarUnavailable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SentOnceTest extends TestCase
{
    use \Dapr\Tests\Mocks\CleanDaprEnvironment;

    /** @var list<string> first lines of the requests that the sidecar has received */
    private array $received = [];

    /**
     * cURL repeats a request by itself when a connection that it uses again ends without a response.
     */
    #[DataProvider('callsWithEffects')]
    public function testACallWithEffectsIsSentOnce(string $method, string $path): void
    {
        try {
            $this->callTwice($method, $path);
            self::fail('The second call got no answer');
        } catch (SidecarUnavailable $failure) {
            self::assertNotInstanceOf(ConnectionFailed::class, $failure);
            self::assertStringContainsString('Whether the call was executed is unknown', $failure->getMessage());
        }
        self::assertSame(["{$method} {$path}", "{$method} {$path}"], $this->received);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function callsWithEffects(): iterable
    {
        yield 'publish' => ['POST', '/v1.0/publish/pubsub/orders'];
        yield 'actor method' => ['PUT', '/v1.0/actors/Counter/1/method/add'];
        yield 'actor method in the app' => ['PUT', '/actors/Counter/1/method/add'];
        yield 'invocation' => ['GET', '/v1.0/invoke/billing/method/pay'];
    }

    public function testAPrefixOfTheEndpointHidesNoEffects(): void
    {
        try {
            $this->callTwice('PUT', '/v1.0/actors/Counter/1/method/add', '/dapr');
            self::fail('The second call got no answer');
        } catch (SidecarUnavailable) {
        }
        self::assertSame(array_fill(0, 2, 'PUT /dapr/v1.0/actors/Counter/1/method/add'), $this->received);
    }

    public function testAReadIsRepeated(): void
    {
        self::assertSame('ok', $this->callTwice('GET', '/v1.0/state/store/key'));
        self::assertCount(3, $this->received);
    }

    private function callTwice(string $method, string $path, string $prefix = ''): string
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($listener);
        $port = substr((string) stream_socket_get_name($listener, false), strlen('127.0.0.1:'));
        $transport = new CurlTransport(new SidecarConfig("http://127.0.0.1:{$port}{$prefix}"), timeout: 10.0);
        $call = static fn(): string => (string) Await::response($transport, $method, $path)->getBody();

        return Concurrent::race(
            static function () use ($call): string {
                $call();

                return $call();
            },
            function () use ($listener): never {
                $first = $this->accept($listener);
                $this->answer($first);
                // The second request arrives over the same connection, which then ends.
                $this->read($first);
                fclose($first);
                while (true) {
                    $this->answer($this->accept($listener));
                }
            },
        );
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
