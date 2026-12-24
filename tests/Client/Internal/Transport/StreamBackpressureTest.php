<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Internal\Transport;

use Closure;
use Dapr\Client\SidecarConfig;
use Dapr\Client\Handlers\BinaryStoreHandler;
use Dapr\Client\Handlers\CryptoHandler;
use Dapr\Client\Internal\Transport\CurlTransport;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Tests\Mocks\FixtureServer;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;

/**
 * Streamed responses against a single-worker server that only finishes a response as fast as the client reads it. The
 * entry point has to hand the open stream to its caller without giving the turn to a sibling: the sibling's request
 * would otherwise wait for headers the busy server cannot send until the first caller has drained its stream.
 */
final class StreamBackpressureTest extends TestCase
{
    private const int BODY = 16 * 1024 * 1024;

    private static ?FixtureServer $server = null;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::$server = FixtureServer::start(__DIR__ . '/backpressure-server.py');
        if (self::$server === null) {
            self::markTestSkipped('python3 is needed for the backpressure server');
        }
    }

    #[\Override]
    public static function tearDownAfterClass(): void
    {
        self::$server?->stop();
    }

    #[\Override]
    protected function tearDown(): void
    {
        self::assertSame(0, Scheduler::get()->liveTasks());
    }

    /**
     * @return iterable<string, array{Closure(CurlTransport): StreamInterface}>
     */
    public static function streamedCalls(): iterable
    {
        yield 'binary store getStream' => [
            static fn(CurlTransport $transport): StreamInterface => new BinaryStoreHandler($transport)->getStream(
                'store',
                'file',
            ),
        ];
        yield 'crypto encryptStream' => [
            static fn(CurlTransport $transport): StreamInterface => new CryptoHandler($transport)->encryptStream(
                'vault',
                'key',
                Utils::streamFor('plain'),
                'RSA',
            ),
        ];
        yield 'crypto decryptStream' => [
            static fn(CurlTransport $transport): StreamInterface => new CryptoHandler($transport)->decryptStream(
                'vault',
                'key',
                Utils::streamFor('sealed'),
            ),
        ];
    }

    /**
     * @param Closure(CurlTransport): StreamInterface $call
     */
    #[DataProvider('streamedCalls')]
    public function testTheFirstCallerCanDrainAndCloseItsStreamBeforeASiblingStarts(Closure $call): void
    {
        $port = self::$server?->port ?? 0;
        $transport = new CurlTransport(new SidecarConfig("http://127.0.0.1:{$port}"), timeout: 3.0);
        $drain = static function () use ($call, $transport): int {
            $stream = $call($transport);
            $total = 0;
            while (!$stream->eof()) {
                $total += strlen($stream->read(65536));
            }
            $stream->close();

            return $total;
        };

        $totals = Concurrent::all($drain, $drain);

        self::assertSame([self::BODY, self::BODY], $totals);
    }
}
