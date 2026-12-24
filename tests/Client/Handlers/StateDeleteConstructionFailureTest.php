<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\Internal\Transport\SidecarTransport;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use PHPUnit\Framework\TestCase;

final class StateDeleteConstructionFailureTest extends TestCase
{
    public function testARequestThatCannotBeBuiltCancelsTheOnesAlreadyDispatched(): void
    {
        $cancelled = [];
        $transport = new class($cancelled) implements SidecarTransport {
            private int $calls = 0;

            /** @param list<string> $cancelled */
            public function __construct(
                private array &$cancelled,
            ) {}

            #[\Override]
            public function request(string $method, string $path, array $options = []): PromiseInterface
            {
                if (++$this->calls === 2) {
                    throw new \RuntimeException('the second request cannot be built');
                }

                return new Promise(null, function () use ($path): void {
                    $this->cancelled[] = $path;
                });
            }
        };

        try {
            new StateHandler($transport)->delete('s', 'a', 'b');
            self::fail('Construction failure must surface');
        } catch (\RuntimeException) {
        }

        self::assertSame(['/v1.0/state/s/a'], $cancelled, 'First delete should be cancelled rather than left pending');
    }
}
