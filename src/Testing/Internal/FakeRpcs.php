<?php

declare(strict_types=1);

namespace Dapr\Testing\Internal;

use Dapr\Grpc\Internal\Codec;
use Dapr\Grpc\Internal\Schema;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * Registry of the gRPC responses configured on {@see \Dapr\Testing\FakeSidecar}.
 *
 * @internal
 */
final class FakeRpcs
{
    /** @var array<string, array<string, mixed>|Throwable> */
    private array $answers = [];

    /**
     * @param array<string, mixed>|Throwable $answer
     *
     * @throws InvalidArgumentException when the SDK does not call the method, or the response has other fields
     */
    public function set(string $method, array|Throwable $answer): void
    {
        $response = Schema::RPCS["/{$method}"][1] ?? throw new InvalidArgumentException(
            "The SDK does not call {$method}",
        );
        // Through the codec, so that omitted fields get the defaults a real response has.
        $this->answers[$method] = is_array($answer)
            ? new Codec()->decode($response, new Codec()->encode($response, $answer))
            : $answer;
    }

    /**
     * @return array<string, mixed>
     */
    public function call(string $method): array
    {
        $answer = $this->answers[$method] ?? throw new LogicException(
            "FakeSidecar has no response for {$method}: configure one with respondToRpc('{$method}', ...)",
        );

        return $answer instanceof Throwable ? throw $answer : $answer;
    }
}
