<?php

namespace App\Enums;

enum FeatureChangeLogAction: string
{
    case Create = 'create';
    case Update = 'update';
    case Delete = 'delete';
}
