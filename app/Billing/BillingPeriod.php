<?php

namespace App\Billing;

use App\Billing\Enums\PlanInterval;
use Carbon\CarbonImmutable;

final class BillingPeriod
{
    /** The n-th period boundary after the anchor, without month overflow (Jan 31 + 1 month = Feb 28). */
    public static function boundary(CarbonImmutable $anchor, PlanInterval $interval, int $n): CarbonImmutable
    {
        return match ($interval) {
            PlanInterval::Month => $anchor->addMonthsNoOverflow($n),
            PlanInterval::Year => $anchor->addYearsNoOverflow($n),
        };
    }

    /** The first period boundary strictly after $after. */
    public static function nextBoundary(CarbonImmutable $anchor, PlanInterval $interval, CarbonImmutable $after): CarbonImmutable
    {
        $months = (int) floor(abs($anchor->diffInMonths($after)));
        $n = max(1, $interval === PlanInterval::Month ? $months : intdiv($months, 12));

        while (true) {
            $candidate = self::boundary($anchor, $interval, $n);
            if ($candidate->greaterThan($after)) {
                return $candidate;
            }
            $n++;
        }
    }
}
