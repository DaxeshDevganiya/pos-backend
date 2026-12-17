<?php

namespace App\Enums;

enum CustomerType: string
{
    case WalkIn = 'walk_in';
    case Regular = 'regular';
    case Office = 'office';
    case Hostel = 'hostel';
    case Other = 'other';
}
