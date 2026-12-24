<?php

declare(strict_types=1);

namespace App\Controller\Payload;

use Symfony\Component\Validator\Constraints as Assert;

/** Request body of `POST /orders/{orderId}/pay`. */
final readonly class PayOrderPayload
{
    public function __construct(
        #[Assert\NotBlank]
        public string $method,
    ) {}
}
