<?php

declare(strict_types=1);

namespace App\Controller;

use App\Domain\Order\OrderHandler;
use App\Domain\Order\PlaceOrder;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;

/**
 * POST /orders — place a new order; responds 201 with the generated id.
 */
final readonly class PlaceOrderController
{
    public function __construct(private OrderHandler $orders)
    {
    }

    #[Route('/orders', name: 'place_order', methods: ['POST'])]
    public function __invoke(
        #[MapRequestPayload]
        PlaceOrder $command,
    ): JsonResponse {
        $orderId = $this->orders->place($command);

        return new JsonResponse(['orderId' => $orderId->toString()], 201);
    }
}
