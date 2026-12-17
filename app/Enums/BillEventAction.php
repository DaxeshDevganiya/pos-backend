<?php

namespace App\Enums;

enum BillEventAction: string
{
    case ItemRemoved = 'item_removed';
    case Cancelled = 'cancelled';
    case DeletedAfterPrint = 'deleted_after_print';
    case Discount = 'discount';
    case PriceOverride = 'price_override';
    case Reprint = 'reprint';
    case Refund = 'refund';
    case PaymentChanged = 'payment_changed';
}
