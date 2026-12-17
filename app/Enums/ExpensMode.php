<?php

namespace App\Enums;

enum ExpensMode: string
{
    case Cash = 'cash';
    case Upi = 'upi';
    case Card = 'card';
    case Bank = 'bank';
    case Credit = 'credit';
}
