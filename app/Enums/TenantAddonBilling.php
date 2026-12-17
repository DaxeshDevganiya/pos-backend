<?php

namespace App\Enums;

enum TenantAddonBilling: string
{
    case Monthly = 'monthly';
    case Yearly = 'yearly';
    case OneTime = 'one_time';
    case Free = 'free';
}
