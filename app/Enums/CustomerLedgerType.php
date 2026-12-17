<?php

namespace App\Enums;

enum CustomerLedgerType: string
{
    case Charge = 'charge';
    case Payment = 'payment';
    case Adjustment = 'adjustment';
}
