<?php

namespace App\Enums;

enum BillOrderType: string
{
    case DineIn = 'dine_in';
    case Takeaway = 'takeaway';
    case Parcel = 'parcel';
    case QrOrder = 'qr_order';
}
