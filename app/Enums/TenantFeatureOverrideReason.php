<?php

namespace App\Enums;

enum TenantFeatureOverrideReason: string
{
    case Grandfathered = 'grandfathered';
    case Promo = 'promo';
    case Support = 'support';
    case Requested = 'requested';
    case Other = 'other';
}
