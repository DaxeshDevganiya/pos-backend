<?php

namespace App\Enums;

enum AdminUserRole: string
{
    case SuperAdmin = 'super_admin';
    case Support = 'support';
}
