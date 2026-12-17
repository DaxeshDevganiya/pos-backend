<?php

namespace App\Enums;

enum SubscriptionBillingCycle: string
{
    case Monthly = 'monthly';
    case Yearly = 'yearly';
}
