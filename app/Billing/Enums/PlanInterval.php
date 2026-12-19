<?php

namespace App\Billing\Enums;

enum PlanInterval: string
{
    case Month = 'month';
    case Year = 'year';
}
