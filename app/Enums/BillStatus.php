<?php

namespace App\Enums;

enum BillStatus: string
{
    case Open = 'open';
    case Paid = 'paid';
    case Tab = 'tab';
    case Cancelled = 'cancelled';
    case Refunded = 'refunded';
}
