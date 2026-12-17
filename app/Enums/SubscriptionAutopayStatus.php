<?php

namespace App\Enums;

enum SubscriptionAutopayStatus: string
{
    case None = 'none';
    case Pending = 'pending';
    case Active = 'active';
    case Revoked = 'revoked';
}
