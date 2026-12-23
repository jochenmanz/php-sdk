<?php

declare(strict_types=1);

namespace App\Controller;

use App\Actor\CartInterface;
use Dapr\Actors\ActorProxy;
use Dapr\Client\DaprClient;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

final readonly class CartController
{
    public function __construct(
        private ActorProxy $actors,
        private DaprClient $dapr,
    ) {}

    #[Route('/cart/{customer}', methods: ['GET'])]
    public function show(string $customer): JsonResponse
    {
        return new JsonResponse($this->cart($customer)->items());
    }

    #[Route('/cart/{customer}/{item}', methods: ['POST'])]
    public function add(string $customer, string $item): JsonResponse
    {
        $this->cart($customer)->add($item);

        return $this->show($customer);
    }

    /** Publishes the order; {@see \App\Handler\OrderHandler} receives it and empties the cart. */
    #[Route('/order/{customer}', methods: ['POST'])]
    public function order(string $customer): JsonResponse
    {
        $order = ['customer' => $customer, 'items' => $this->cart($customer)->items()];
        $this->dapr->pubsub->publish(pubsubName: 'pubsub', topicName: 'orders', data: $order);

        return new JsonResponse($order, 202);
    }

    private function cart(string $customer): CartInterface
    {
        return $this->actors->get(CartInterface::class, $customer);
    }
}
