<?php

namespace App\Billing\Demo;

use App\Models\Coupon;
use App\Models\Plan;

/** The plans and coupons of Lumen Notes, the made-up product in the demo. */
final class Catalog
{
    /** @return array{0: array<string, Plan>, 1: array<string, Coupon>} */
    public static function install(): array
    {
        $out = [[], []];
        $plans = [
            ['starter-monthly', 'Starter', 1500, 'month', false, 14, 1, 'For one person: unlimited notes and 10 GB.'],
            ['team-monthly', 'Team', 1200, 'month', true, 14, 2, 'Shared spaces, comments and guest access.'],
            ['team-yearly', 'Team (yearly)', 12000, 'year', true, 0, 2, 'Team, paid yearly: two months free.'],
            ['business-monthly', 'Business', 2500, 'month', true, 14, 3, 'SSO, audit log, admin controls and priority support.'],
            ['business-yearly', 'Business (yearly)', 25000, 'year', true, 0, 3, 'Business, paid yearly: two months free.'],
        ];
        foreach ($plans as [$code, $name, $price, $interval, $perSeat, $trial, $tier, $description]) {
            $out[0][$code] = Plan::updateOrCreate(['code' => $code], [
                'name' => $name, 'price_cents' => $price, 'currency' => 'USD', 'interval' => $interval,
                'active' => true, 'per_seat' => $perSeat, 'trial_days' => $trial, 'tier' => $tier, 'description' => $description,
            ]);
        }
        $coupons = [
            ['LAUNCH25', 'Launch offer', 25, null, Coupon::REPEATING, 3, 60],
            ['WELCOME10', 'Welcome', null, 1000, Coupon::ONCE, null, null],
            ['NONPROFIT50', 'Nonprofit', 50, null, Coupon::FOREVER, null, null],
            ['STAY20', 'Thanks for staying', 20, null, Coupon::REPEATING, 3, null],
        ];
        foreach ($coupons as [$code, $name, $pct, $amount, $duration, $months, $max]) {
            $out[1][$code] = Coupon::updateOrCreate(['code' => $code], [
                'name' => $name, 'percent_off' => $pct, 'amount_off_cents' => $amount,
                'duration' => $duration, 'duration_months' => $months, 'max_redemptions' => $max, 'active' => true,
            ]);
        }

        return $out;
    }
}
