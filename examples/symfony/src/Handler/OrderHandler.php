<?php

declare(strict_types=1);

namespace App\Handler;

use App\Actor\CartInterface;
use Dapr\Actors\ActorProxy;
use Dapr\AppCallback\DeliveryStatus;
use Dapr\AppCallback\TopicEvent;
use Dapr\AppCallback\TopicHandler;
use Dapr\PubSub\Subscription;
use Psr\Log\LoggerInterface;

#[Subscription('pubsub', 'orders')]
final readonly class OrderHandler implements TopicHandler
{
    public function __construct(
        private ActorProxy $actors,
        private LoggerInterface $logger,
    ) {}

    #[\Override]
    public function handle(TopicEvent $event): DeliveryStatus
    {
        $customer = $event->event->data['customer'];
        $this->actors->get(CartInterface::class, $customer)->clear();
        $this->logger->notice('Order of {customer} received', ['customer' => $customer]);

        return DeliveryStatus::Success;
    }
}
