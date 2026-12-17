<?php

namespace App\Enums;

enum FeatureLimitPeriod: string
{
    case None = 'none';
    case Day = 'day';
    case Month = 'month';
}
