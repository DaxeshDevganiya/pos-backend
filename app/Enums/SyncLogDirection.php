<?php

namespace App\Enums;

enum SyncLogDirection: string
{
    case Push = 'push';
    case Pull = 'pull';
}
