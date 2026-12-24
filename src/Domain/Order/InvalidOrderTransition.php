<?php

declare(strict_types=1);

namespace App\Domain\Order;

/** Raised as an exception by the aggregate; the API maps it to HTTP 422. */
final class InvalidOrderTransition extends \DomainException
{
}
