<?php

namespace App\Enums;

enum AlertType: string
{
    case DeletedAfterPrint = 'deleted_after_print';
    case ExcessCancellations = 'excess_cancellations';
    case ExcessDiscount = 'excess_discount';
    case CashMismatch = 'cash_mismatch';
    case LowStock = 'low_stock';
    case SupplierDue = 'supplier_due';
    case TabOverdue = 'tab_overdue';
    case PriceOverride = 'price_override';
    case PaymentChanged = 'payment_changed';
    case UnsyncedDevice = 'unsynced_device';
}
