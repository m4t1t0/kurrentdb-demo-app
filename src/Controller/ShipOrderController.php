<?php

declare(strict_types=1);

namespace App\Controller;

use App\Controller\Payload\ShipOrderPayload;
use App\Domain\Order\OrderHandler;
use App\Domain\Order\ShipOrder;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;

/**
 * POST /orders/{orderId}/ship — ship a paid order; responds 204.
 */
final readonly class ShipOrderController
{
    public function __construct(private OrderHandler $orders)
    {
    }

    /**
     * the route requirement guarantees a non-empty UUID string
     *
     * @param non-empty-string $orderId
     */
    #[Route('/orders/{orderId}/ship', name: 'ship_order', methods: ['POST'], requirements: ['orderId' => '[0-9a-fA-F-]{36}'])]
    public function __invoke(
        string $orderId,
        #[MapRequestPayload]
        ShipOrderPayload $payload,
    ): Response {
        $this->orders->ship(new ShipOrder($orderId, $payload->carrier));

        return new Response('', 204);
    }
}
