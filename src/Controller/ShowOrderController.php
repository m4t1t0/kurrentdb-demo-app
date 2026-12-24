<?php

declare(strict_types=1);

namespace App\Controller;

use App\Domain\Order\Order;
use App\Domain\Order\OrderHandler;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * GET /orders/{orderId} — the order, reconstructed by replaying its
 * stream through the adapter (the read side of event sourcing, before
 * any read model).
 */
final readonly class ShowOrderController
{
    public function __construct(private OrderHandler $orders)
    {
    }

    /**
     * the route requirement guarantees a non-empty UUID string
     *
     * @param non-empty-string $orderId
     */
    #[Route('/orders/{orderId}', name: 'show_order', methods: ['GET'], requirements: ['orderId' => '[0-9a-fA-F-]{36}'])]
    public function __invoke(string $orderId): JsonResponse
    {
        $order = $this->orders->show(\App\Domain\Order\OrderId::fromString($orderId));

        return new JsonResponse([
            'orderId' => $orderId,
            'status' => $order->status()->value,
            'total' => $order->total(),
        ]);
    }
}
