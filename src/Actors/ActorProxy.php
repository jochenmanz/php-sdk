<?php

declare(strict_types=1);

namespace Dapr\Actors;

use Dapr\Actors\Internal\ProxyClass;
use Dapr\Client\Handlers\ActorHandler;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

class ActorProxy
{
    public function __construct(
        private ActorHandler $actorHandler,
        private LoggerInterface $logger = new NullLogger(),
        private ?string $proxyCacheDir = null,
    ) {}

    /**
     * @template T of object
     *
     * @param class-string<T> $interface
     * @param ?string $actorType the actor type the sidecar knows the actor by, as registered with `actors([...])`.
     *                           Defaults to the interface's short name without an `I` prefix or `Interface` suffix
     *                           (`ICounter` and `CounterInterface` both call `Counter`), which is also the type the
     *                           framework bridges give an actor class named `Counter`.
     *
     * @return T
     *
     * @throws \InvalidArgumentException when `$interface` is not an interface
     * @throws \RuntimeException when the proxy class is not generated yet and the cache directory is not writable
     */
    public function get(string $interface, string $id, ?string $actorType = null): object
    {
        $actorType ??= self::defaultType($interface);
        $this->logger->debug('Getting actor proxy for {i}||{id}', ['i' => $interface, 'id' => $id]);

        $class = ProxyClass::for($interface, $this->proxyCacheDir);
        $proxy = new $class($interface);
        $proxy->init($this->actorHandler, new ActorReference(id: $id, actorType: $actorType));

        // @mago-expect analysis:invalid-return-statement — ProxyClass declares the class to implement T
        return $proxy;
    }

    /**
     * @param class-string $interface
     */
    private static function defaultType(string $interface): string
    {
        $short = substr($interface, (int) strrpos('\\' . $interface, '\\'));
        if (str_ends_with($short, 'Interface') && strlen($short) > 9) {
            return substr($short, 0, -9);
        }

        return preg_match('/^I[A-Z]/', $short) === 1 ? substr($short, 1) : $short;
    }
}
