<?php

namespace App\Enums;

enum BillPaymentMode: string
{
    case Cash = 'cash';
    case Upi = 'upi';
    case Card = 'card';
    case Tab = 'tab';
    case Other = 'other';
}
