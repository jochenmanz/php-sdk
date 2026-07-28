<?php

declare(strict_types=1);

namespace Dapr\Actors;

use Dapr\Actors\Internal\InternalProxy;
use Dapr\Client\Handlers\ActorHandler;
use LogicException;
use Psr\Log\LoggerInterface;

class ActorProxy
{
    public function __construct(
        private ActorHandler $actorHandler,
        private LoggerInterface $logger,
    ) {}

    /**
     * @param class-string $interface
     */
    public function get(string $interface, string $id, string $actorType): object
    {
        $this->logger->debug('Getting actor proxy for {i}||{id}', ['i' => $interface, 'id' => $id]);

        $reference = new ActorReference(id: $id, actorType: $actorType);

        $proxy = new InternalProxy();
        $ref = new \ReflectionClass($proxy);
        $ref->getProperty('actorHandler')->setValue($proxy, $this->actorHandler);
        $ref->getProperty('reference')->setValue($proxy, $reference);

        return $proxy;
    }
}
