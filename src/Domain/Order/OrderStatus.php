<?php

declare(strict_types=1);

namespace App\Domain\Order;

/** The order lifecycle: draft → placed → paid → shipped → delivered. */
enum OrderStatus: string
{
    case Draft = 'draft';
    case Placed = 'placed';
    case Paid = 'paid';
    case Shipped = 'shipped';
    case Delivered = 'delivered';
}
