<?php

namespace Tests;

use App\Models\Customer;
use App\Models\Plan;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /** Headers for an authenticated API call. */
    protected function auth(): array
    {
        return ['Authorization' => 'Bearer test-api-key', 'Accept' => 'application/json'];
    }

    protected function plan(string $code, int $priceCents, string $interval = 'month'): Plan
    {
        return Plan::factory()->create([
            'code' => $code,
            'name' => ucfirst($code),
            'price_cents' => $priceCents,
            'interval' => $interval,
        ]);
    }

    protected function customer(): Customer
    {
        return Customer::factory()->create();
    }
}
