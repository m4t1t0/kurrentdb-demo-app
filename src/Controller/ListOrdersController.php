<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\OrderSummary;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * GET /orders — the read model list, fed by the projection consumer
 * (app:project:orders). Event sourcing's read side: this endpoint never
 * touches KurrentDB.
 */
final readonly class ListOrdersController
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    #[Route('/orders', name: 'list_orders', methods: ['GET'])]
    public function __invoke(): JsonResponse
    {
        $summaries = $this->entityManager
            ->getRepository(OrderSummary::class)
            ->findBy([], ['orderId' => 'ASC']);

        return new JsonResponse(['orders' => array_map(
            static fn (OrderSummary $summary): array => [
                'orderId' => $summary->orderId(),
                'status' => $summary->status(),
                'total' => $summary->total(),
                'version' => $summary->version(),
            ],
            $summaries,
        )]);
    }
}
