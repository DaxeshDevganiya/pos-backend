<?php

namespace App\Enums;

enum TenantAddonStatus: string
{
    case Trial = 'trial';
    case Active = 'active';
    case Cancelled = 'cancelled';
}
