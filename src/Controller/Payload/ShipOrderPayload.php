<?php

declare(strict_types=1);

namespace App\Controller\Payload;

use Symfony\Component\Validator\Constraints as Assert;

/** Request body of `POST /orders/{orderId}/ship`. */
final readonly class ShipOrderPayload
{
    public function __construct(
        #[Assert\NotBlank]
        public string $carrier,
    ) {}
}
