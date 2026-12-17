<?php

namespace App\Enums;

enum FeatureChangeLogEntity: string
{
    case Plan = 'plan';
    case PlanFeature = 'plan_feature';
    case Feature = 'feature';
    case Override = 'override';
    case Addon = 'addon';
    case Subscription = 'subscription';
}
