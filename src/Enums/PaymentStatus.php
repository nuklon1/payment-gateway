<?php

declare(strict_types=1);

namespace Nuklon\PaymentGateway\Enums;

enum PaymentStatus: string
{
    case Pending = 'pending';
    case Paid = 'paid';
    case Canceled = 'canceled';
    case Failed = 'failed';
    case Refunded = 'refunded';
    case Ignored = 'ignored'; // Для служебных апдейтов (например, pre_checkout_query в TG)
}
