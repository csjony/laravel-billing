<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_requires_the_api_key(): void
    {
        $this->getJson('/api/plans')->assertUnauthorized();
        $this->getJson('/api/plans', ['Authorization' => 'Bearer wrong'])->assertUnauthorized();
        $this->getJson('/api/plans', $this->auth())->assertOk();
    }

    public function test_lists_only_active_plans_cheapest_first(): void
    {
        $this->plan('pro', 2900);
        $this->plan('starter', 900);
        $this->plan('legacy', 500)->update(['active' => false]);

        $this->getJson('/api/plans', $this->auth())
            ->assertOk()
            ->assertJsonPath('data.*.code', ['starter', 'pro']);
    }

    public function test_creates_a_customer_and_rejects_duplicates(): void
    {
        $body = ['name' => 'Acme Ltd', 'email' => 'billing@acme.test'];

        $this->postJson('/api/customers', $body, $this->auth())
            ->assertCreated()
            ->assertJsonPath('data.email', 'billing@acme.test');

        $this->postJson('/api/customers', $body, $this->auth())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');
    }
}
