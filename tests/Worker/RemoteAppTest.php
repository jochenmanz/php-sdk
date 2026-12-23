<?php

declare(strict_types=1);

use Dapr\Concurrency\Concurrent;
use Dapr\Exceptions\DaprException;
use Dapr\Worker\Internal\RemoteApp;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RemoteAppTest extends TestCase
{
    private const string OK = "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok";

    private const string CUT_OFF = "HTTP/1.1 200 OK\r\nContent-Length: 50\r\nConnection: close\r\n\r\nok";

    private string $address;

    /** Requests that the web server has received. */
    private int $received = 0;

    #[\Override]
    protected function setUp(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $this->address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
    }

    public function testACallbackWaitsForAWebServerThatIsDown(): void
    {
        self::assertSame('ok', $this->handle(new RemoteApp("http://{$this->address}", 5.0), [self::OK], startAfter: 0.2));
    }

    #[DataProvider('lostAnswers')]
    public function testAnEventWithoutACompleteAnswerIsRepeated(string $answer): void
    {
        $app = new RemoteApp("http://{$this->address}", 5.0, mayRepeat: true);

        self::assertSame('ok', $this->handle($app, [$answer, self::OK]));
        self::assertSame(2, $this->received);
    }

    #[DataProvider('lostAnswers')]
    public function testACallThatTheAppMayHaveReceivedIsNotRepeated(string $answer): void
    {
        try {
            $this->handle(new RemoteApp("http://{$this->address}", 5.0), [$answer, self::OK]);
            self::fail('A lost answer must not look like a response');
        } catch (DaprException $failure) {
            self::assertStringStartsWith('The app did not respond', $failure->getMessage());
        }
        self::assertSame(1, $this->received);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function lostAnswers(): iterable
    {
        yield 'no answer' => [''];
        yield 'incomplete answer' => [self::CUT_OFF];
    }

    public function testTheErrorOfAProxyIsRepeatedOnlyForEvents(): void
    {
        $answers = ["HTTP/1.1 502 Bad Gateway\r\nContent-Length: 4\r\nConnection: close\r\n\r\ndown", self::OK];
        self::assertSame('ok', $this->handle(
            new RemoteApp("http://{$this->address}", 5.0, mayRepeat: true),
            $answers,
        ));

        $this->received = 0;
        self::assertSame('down', $this->handle(new RemoteApp("http://{$this->address}", 5.0), $answers));
        self::assertSame(1, $this->received);
    }

    public function testTheWaitEndsWithTheTimeout(): void
    {
        $began = microtime(true);
        try {
            new RemoteApp("http://{$this->address}", 0.7, mayRepeat: true)->handle(new ServerRequest('POST', '/orders'));
            self::fail('Nothing listens there');
        } catch (DaprException) {
            $seconds = microtime(true) - $began;
        }
        self::assertGreaterThan(0.45, $seconds, 'There must be a second attempt');
        self::assertLessThan(10.0, $seconds);
    }

    public function testTheDiscoveryDoesNotWait(): void
    {
        $began = microtime(true);
        try {
            new RemoteApp("http://{$this->address}", 60.0, mayRepeat: true)->handle(new ServerRequest('GET', '/x'));
            self::fail('Nothing listens there');
        } catch (DaprException) {
            self::assertLessThan(10.0, microtime(true) - $began);
        }
    }

    /**
     * @param list<string> $answers one per connection; an empty one closes it without a response
     */
    private function handle(RemoteApp $app, array $answers, float $startAfter = 0.0): string
    {
        return Concurrent::race(
            static fn(): string => (string) $app->handle(new ServerRequest('POST', '/orders', [], '{}'))->getBody(),
            function () use ($answers, $startAfter): never {
                Concurrent::delay($startAfter);
                $server = stream_socket_server("tcp://{$this->address}");
                self::assertIsResource($server);
                while (true) {
                    $connection = @stream_socket_accept($server, 0.0);
                    if ($connection !== false) {
                        // The client runs in this process, so a blocking read would keep it from sending.
                        stream_set_blocking($connection, false);
                        while ((string) fread($connection, 8192) === '' && !feof($connection)) {
                            Concurrent::delay(0.002);
                        }
                        fwrite($connection, $answers[$this->received++] ?? '');
                        fclose($connection);
                    }
                    Concurrent::delay(0.01);
                }
            },
        );
    }
}
