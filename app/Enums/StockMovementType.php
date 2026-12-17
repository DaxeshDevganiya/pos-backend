<?php

namespace App\Enums;

enum StockMovementType: string
{
    case Purchase = 'purchase';
    case Sale = 'sale';
    case Wastage = 'wastage';
    case Adjustment = 'adjustment';
    case Transfer = 'transfer';
}
