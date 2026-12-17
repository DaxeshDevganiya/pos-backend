<?php

namespace App\Enums;

enum MenuScanStatus: string
{
    case Uploaded = 'uploaded';
    case Processing = 'processing';
    case Review = 'review';
    case Confirmed = 'confirmed';
    case Failed = 'failed';
}
