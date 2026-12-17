<?php

namespace App\Enums;

enum ActivityLogActorType: string
{
    case User = 'user';
    case Device = 'device';
    case Admin = 'admin';
    case System = 'system';
}
