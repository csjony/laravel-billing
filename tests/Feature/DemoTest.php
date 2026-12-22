<?php

namespace Tests\Feature;

use App\Models\Invoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DemoTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_demo_is_off_unless_turned_on(): void
    {
        $this->artisan('billing:demo')->assertFailed();
        $this->get('/demo/config')->assertNotFound();
        $this->getJson('/')->assertJsonPath('service', 'laravel-billing');
    }

    public function test_loads_customers_with_history_and_serves_the_portal(): void
    {
        config(['billing.demo' => true]);

        $this->artisan('billing:demo')->assertSuccessful();
        $this->artisan('billing:demo')->assertSuccessful(); // starts over, no duplicates

        $customers = $this->getJson('/api/customers', $this->auth())->assertOk()->json('data');
        $this->assertCount(4, $customers);
        $this->assertSame('Northwind Studio', $customers[0]['name']);
        $this->assertSame('pro-monthly', $customers[0]['subscriptions'][0]['plan']['code']);
        $this->assertTrue($customers[3]['subscriptions'][0]['cancel_at_period_end']);

        // Northwind started 75 days ago: first period plus renewals, older ones paid, the current one open.
        $invoices = Invoice::where('customer_id', $customers[0]['id'])->orderBy('id')->get();
        $this->assertGreaterThanOrEqual(3, $invoices->count());
        $this->assertSame('paid', $invoices->first()->status->value);
        $this->assertSame('open', $invoices->last()->status->value);

        $this->get('/demo/config')->assertOk()->assertJsonPath('api_key', config('billing.api_key'));
        $this->get('/')->assertOk()->assertSee('Billing portal');
    }
}
