<?php

namespace App\Enums;

enum ExpenseSource: string
{
    case Manual = 'manual';
    case Voice = 'voice';
    case Photo = 'photo';
}
