<?php

declare(strict_types=1);

namespace App\Controller;

use App\Controller\Payload\PayOrderPayload;
use App\Domain\Order\OrderHandler;
use App\Domain\Order\PayOrder;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;

/**
 * POST /orders/{orderId}/pay — pay a placed order; responds 204.
 */
final readonly class PayOrderController
{
    public function __construct(private OrderHandler $orders)
    {
    }

    /**
     * the route requirement guarantees a non-empty UUID string
     *
     * @param non-empty-string $orderId
     */
    #[Route('/orders/{orderId}/pay', name: 'pay_order', methods: ['POST'], requirements: ['orderId' => '[0-9a-fA-F-]{36}'])]
    public function __invoke(
        string $orderId,
        #[MapRequestPayload]
        PayOrderPayload $payload,
    ): Response {
        $this->orders->pay(new PayOrder($orderId, $payload->method));

        return new Response('', 204);
    }
}
