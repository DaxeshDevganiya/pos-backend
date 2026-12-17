<?php

namespace App\Enums;

enum CustomerLedgerMode: string
{
    case Cash = 'cash';
    case Upi = 'upi';
    case Card = 'card';
    case Bank = 'bank';
    case Other = 'other';
}
