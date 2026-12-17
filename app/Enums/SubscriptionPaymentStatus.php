<?php

namespace App\Enums;

enum SubscriptionPaymentStatus: string
{
    case Created = 'created';
    case Paid = 'paid';
    case Failed = 'failed';
    case Refunded = 'refunded';
}
