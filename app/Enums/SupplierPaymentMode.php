<?php

namespace App\Enums;

enum SupplierPaymentMode: string
{
    case Cash = 'cash';
    case Upi = 'upi';
    case Bank = 'bank';
    case Other = 'other';
}
