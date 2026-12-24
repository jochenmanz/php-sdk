<?php

declare(strict_types=1);

namespace Dapr\Tests\Worker;

use Closure;
use Dapr\Concurrency\Concurrent;
use Dapr\Exceptions\DaprException;
use Dapr\Worker\Internal\RemoteApp;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;

final class RemoteAppTest extends TestCase
{
    private const string OK = "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok";
    private const string CUT_OFF = "HTTP/1.1 200 OK\r\nContent-Length: 50\r\nConnection: close\r\n\r\nok";
    private const string PROXY_ERROR = "HTTP/1.1 502 Bad Gateway\r\nContent-Length: 4\r\nConnection: close\r\n\r\ndown";
    private const string PROXY_TIMEOUT = "HTTP/1.1 504 Gateway Timeout\r\nContent-Length: 4\r\nConnection: close\r\n\r\nslow";

    /**
     * A repetition comes half a second after the first attempt, so all cases wait at the same time.
     */
    public function testAnEventIsRepeatedUntilTheAppAnswersButACallThatItMayHaveReceivedIsNot(): void
    {
        $event = static fn(string $address): RemoteApp => new RemoteApp("http://{$address}", 5.0, mayRepeat: true);
        $call = static fn(string $address): RemoteApp => new RemoteApp("http://{$address}", 5.0);

        $began = hrtime(true);
        $outcomes = Concurrent::all(...[
            'event, no answer' => $this->outcome($event, ['', self::OK]),
            'event, incomplete answer' => $this->outcome($event, [self::CUT_OFF, self::OK]),
            'event, error of a proxy' => $this->outcome($event, [self::PROXY_ERROR, self::OK]),
            'event, the app may still work on it' => $this->outcome($event, [self::PROXY_TIMEOUT, self::OK]),
            'call, no answer' => $this->outcome($call, ['', self::OK]),
            'call, incomplete answer' => $this->outcome($call, [self::CUT_OFF, self::OK]),
            'call, error of a proxy' => $this->outcome($call, [self::PROXY_ERROR, self::OK]),
            'call, web server down at first' => $this->outcome($call, [self::OK], startAfter: 0.2),
        ]);

        self::assertSame([
            'event, no answer' => ['ok', 2],
            'event, incomplete answer' => ['ok', 2],
            'event, error of a proxy' => ['ok', 2],
            'event, the app may still work on it' => ['slow', 1],
            'call, no answer' => ['The app did not respond', 1],
            'call, incomplete answer' => ['The app did not respond', 1],
            'call, error of a proxy' => ['down', 1],
            'call, web server down at first' => ['ok', 1],
        ], $outcomes);
        self::assertGreaterThanOrEqual(0.5, (hrtime(true) - $began) / 1e9, 'An app that restarts should not be flooded');
    }

    public function testTheWaitForAWebServerEndsWithTheTimeoutAndDiscoveryDoesNotWait(): void
    {
        $seconds = static function (float $timeout, string $method): float {
            $server = self::listen();
            $address = stream_socket_get_name($server, false);
            fclose($server);
            $began = hrtime(true);
            try {
                new RemoteApp("http://{$address}", $timeout, mayRepeat: true)->handle(new ServerRequest($method, '/orders'));
                self::fail('Nothing listens there');
            } catch (DaprException) {
                return (hrtime(true) - $began) / 1e9;
            }
        };

        $waited = $seconds(0.1, 'POST');
        self::assertGreaterThanOrEqual(0.1, $waited);
        self::assertLessThan(10.0, $waited);
        self::assertLessThan(10.0, $seconds(60.0, 'GET'));
    }

    /**
     * @param Closure(string): RemoteApp $app
     * @param list<string> $answers one per connection; an empty one closes it without a response
     *
     * @return Closure(): array{string, int} what the worker gets, and how many requests the web server has received
     */
    private function outcome(Closure $app, array $answers, float $startAfter = 0.0): Closure
    {
        $server = self::listen();
        $address = (string) stream_socket_get_name($server, false);
        $received = 0;
        if ($startAfter > 0.0) {
            fclose($server);
        }
        $serve = static function () use ($server, $address, $answers, $startAfter, &$received): never {
            if ($startAfter > 0.0) {
                Concurrent::delay($startAfter);
                $server = self::listen($address);
            }
            while (true) {
                $connection = @stream_socket_accept($server, 0.0);
                if ($connection !== false) {
                    // The client runs in this process, so a blocking read would keep it from sending.
                    stream_set_blocking($connection, false);
                    while (($request = (string) fread($connection, 8192)) === '' && !feof($connection)) {
                        Concurrent::delay(0.002);
                    }
                    self::assertStringContainsStringIgnoringCase("\r\nDapr-Reentrancy-Id: chain\r\n", $request);
                    fwrite($connection, $answers[$received++] ?? '');
                    fclose($connection);
                }
                Concurrent::delay(0.01);
            }
        };

        return static function () use ($app, $address, $serve, &$received): array {
            try {
                $answer = Concurrent::race(
                    static fn(): string => (string) $app($address)->handle(new ServerRequest(
                        'POST',
                        '/orders',
                        ['Dapr-Reentrancy-Id' => 'chain'],
                        '{}',
                    ))->getBody(),
                    $serve,
                );
            } catch (DaprException $failure) {
                $answer = explode(':', $failure->getMessage())[0];
            }

            return [$answer, $received];
        };
    }

    /** @return resource */
    private static function listen(string $address = '127.0.0.1:0')
    {
        $server = stream_socket_server("tcp://{$address}");
        self::assertIsResource($server);

        return $server;
    }
}
