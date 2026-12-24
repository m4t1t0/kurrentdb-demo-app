<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * GET /orders — the read model list (the projection consumer in plan step
 * 8 feeds it). Until the projection runs, the list is empty by design.
 */
final readonly class ListOrdersController
{
    #[Route('/orders', name: 'list_orders', methods: ['GET'])]
    public function __invoke(): JsonResponse
    {
        return new JsonResponse(['orders' => []]);
    }
}
