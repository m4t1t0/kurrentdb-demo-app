<?php

declare(strict_types=1);

namespace App\Controller;

use App\Domain\Order\DeliverOrder;
use App\Domain\Order\OrderHandler;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * POST /orders/{orderId}/deliver — deliver a shipped order; responds 204.
 * No body: the only input is the order id from the route.
 */
final readonly class DeliverOrderController
{
    public function __construct(private OrderHandler $orders)
    {
    }

    /**
     * the route requirement guarantees a non-empty UUID string
     *
     * @param non-empty-string $orderId
     */
    #[Route('/orders/{orderId}/deliver', name: 'deliver_order', methods: ['POST'], requirements: ['orderId' => '[0-9a-fA-F-]{36}'])]
    public function __invoke(string $orderId): Response
    {
        $this->orders->deliver(new DeliverOrder($orderId));

        return new Response('', 204);
    }
}
