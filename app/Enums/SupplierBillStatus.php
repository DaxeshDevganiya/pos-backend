<?php

namespace App\Enums;

enum SupplierBillStatus: string
{
    case Unpaid = 'unpaid';
    case Partial = 'partial';
    case Paid = 'paid';
}
