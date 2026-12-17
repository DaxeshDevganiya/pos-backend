<?php

namespace App\Enums;

enum ExpensSource: string
{
    case Manual = 'manual';
    case Voice = 'voice';
    case Photo = 'photo';
}
