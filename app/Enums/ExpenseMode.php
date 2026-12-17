<?php

namespace App\Enums;

enum ExpenseMode: string
{
    case Cash = 'cash';
    case Upi = 'upi';
    case Card = 'card';
    case Bank = 'bank';
    case Credit = 'credit';
}
