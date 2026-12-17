<?php

namespace App\Enums;

enum LoyaltyRuleType: string
{
    case NthVisitFree = 'nth_visit_free';
    case PointsPerRupee = 'points_per_rupee';
    case WinBack = 'win_back';
}
