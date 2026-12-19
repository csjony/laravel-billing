<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Subscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SubscriptionLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->parse('2026-01-31 10:00:00'));
    }

    private function subscribe(string $plan = 'starter'): Subscription
    {
        $customer = $this->customer();
        $id = $this->postJson("/api/customers/{$customer->id}/subscriptions", ['plan' => $plan], $this->auth())
            ->assertCreated()
            ->json('data.id');

        return Subscription::findOrFail($id);
    }

    public function test_subscribing_invoices_the_first_period_with_tax(): void
    {
        $this->plan('starter', 900);
        $sub = $this->subscribe();

        $this->assertSame('2026-02-28', $sub->current_period_end->toDateString());

        $invoice = $sub->invoices()->sole();
        $this->assertSame('open', $invoice->status->value);
        $this->assertSame(900, $invoice->subtotal_cents);
        $this->assertSame(180, $invoice->tax_cents); // 20% in phpunit.xml
        $this->assertSame(1080, $invoice->total_cents);
        $this->assertMatchesRegularExpression('/^INV-2026-\d{6}$/', $invoice->number);

        $this->getJson("/api/invoices/{$invoice->id}", $this->auth())
            ->assertOk()
            ->assertJsonPath('data.lines.0.description', 'Starter (2026-01-31 to 2026-02-28)');
    }

    public function test_one_live_subscription_per_customer(): void
    {
        $this->plan('starter', 900);
        $sub = $this->subscribe();

        $this->postJson("/api/customers/{$sub->customer_id}/subscriptions", ['plan' => 'starter'], $this->auth())
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This customer already has a subscription. Change its plan instead.');
    }

    public function test_renewal_moves_the_period_and_invoices_once(): void
    {
        $this->plan('starter', 900);
        $sub = $this->subscribe();

        $this->travelTo(now()->parse('2026-02-28 10:00:00'));
        $this->artisan('billing:renew')->assertSuccessful();
        $this->artisan('billing:renew')->assertSuccessful(); // running twice changes nothing

        $sub->refresh();
        $this->assertSame('2026-03-31', $sub->current_period_end->toDateString());
        $this->assertSame(2, $sub->invoices()->count());
        $this->assertSame(1, $sub->invoices()->where('reason', Invoice::REASON_RENEWAL)->count());
    }

    public function test_renewal_catches_up_on_missed_periods(): void
    {
        $this->plan('starter', 900);
        $sub = $this->subscribe();

        $this->travelTo(now()->parse('2026-04-30 12:00:00'));
        $this->artisan('billing:renew');

        $sub->refresh();
        $this->assertSame('2026-05-31', $sub->current_period_end->toDateString());
        $this->assertSame(
            ['2026-02-28', '2026-03-31', '2026-04-30'],
            $sub->invoices()->where('reason', Invoice::REASON_RENEWAL)->orderBy('period_start')
                ->get()->map(fn ($i) => $i->period_start->toDateString())->all(),
        );
    }

    public function test_cancel_at_period_end_then_resume(): void
    {
        $this->plan('starter', 900);
        $sub = $this->subscribe();

        $this->postJson("/api/subscriptions/{$sub->id}/cancel", [], $this->auth())
            ->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.cancel_at_period_end', true);

        $this->postJson("/api/subscriptions/{$sub->id}/resume", [], $this->auth())
            ->assertOk()
            ->assertJsonPath('data.cancel_at_period_end', false);
    }

    public function test_cancel_at_period_end_stops_renewal(): void
    {
        $this->plan('starter', 900);
        $sub = $this->subscribe();
        $this->postJson("/api/subscriptions/{$sub->id}/cancel", ['at_period_end' => true], $this->auth());

        $this->travelTo(now()->parse('2026-03-01'));
        $this->artisan('billing:renew');

        $sub->refresh();
        $this->assertSame('canceled', $sub->status->value);
        $this->assertSame('2026-02-28', $sub->canceled_at->toDateString());
        $this->assertSame(1, $sub->invoices()->count());
    }

    public function test_cancel_now_voids_open_invoices(): void
    {
        $this->plan('starter', 900);
        $sub = $this->subscribe();

        $this->postJson("/api/subscriptions/{$sub->id}/cancel", ['at_period_end' => false], $this->auth())
            ->assertOk()
            ->assertJsonPath('data.status', 'canceled');

        $this->assertSame('void', $sub->invoices()->sole()->status->value);
    }

    public function test_upgrade_is_prorated_now(): void
    {
        $this->plan('starter', 1000);
        $this->plan('pro', 3000);
        $this->travelTo(now()->parse('2026-04-01 00:00:00'));
        $sub = $this->subscribe(); // Apr 1 to May 1: 30 days

        $this->travelTo(now()->parse('2026-04-16 00:00:00')); // half the period left
        $response = $this->postJson("/api/subscriptions/{$sub->id}/change-plan", ['plan' => 'pro'], $this->auth())
            ->assertOk()
            ->assertJsonPath('subscription.plan.code', 'pro');

        $this->assertSame([-500, 1500], array_column($response->json('invoice.lines'), 'amount_cents'));
        $this->assertSame(1000, $response->json('invoice.subtotal_cents'));
        $this->assertSame(1200, $response->json('invoice.total_cents'));
        $this->assertSame('2026-05-01', $sub->fresh()->current_period_end->toDateString());
    }

    public function test_downgrade_waits_for_renewal(): void
    {
        $this->plan('starter', 900);
        $this->plan('pro', 2900);
        $sub = $this->subscribe('pro');

        $this->postJson("/api/subscriptions/{$sub->id}/change-plan", ['plan' => 'starter'], $this->auth())
            ->assertOk()
            ->assertJsonPath('subscription.plan.code', 'pro')
            ->assertJsonPath('subscription.pending_plan.code', 'starter')
            ->assertJsonPath('invoice', null);

        $this->travelTo(now()->parse('2026-02-28 10:00:00'));
        $this->artisan('billing:renew');

        $sub->refresh();
        $this->assertSame('starter', $sub->plan->code);
        $this->assertNull($sub->pending_plan_id);
        $this->assertSame(900, $sub->invoices()->where('reason', Invoice::REASON_RENEWAL)->sole()->subtotal_cents);
    }

    public function test_switching_to_yearly_starts_a_new_cycle_at_renewal(): void
    {
        $this->plan('pro', 2900);
        $this->plan('pro-yearly', 29000, 'year');
        $sub = $this->subscribe('pro');

        $this->postJson("/api/subscriptions/{$sub->id}/change-plan", ['plan' => 'pro-yearly'], $this->auth())->assertOk();

        $this->travelTo(now()->parse('2026-02-28 10:00:00'));
        $this->artisan('billing:renew');

        $this->assertSame('2027-02-28', $sub->fresh()->current_period_end->toDateString());
    }

    public function test_unpaid_invoice_past_due_date_marks_subscription_past_due(): void
    {
        $this->plan('starter', 900);
        $sub = $this->subscribe();

        $this->travelTo(now()->parse('2026-02-10'));
        $this->artisan('billing:renew');

        $this->assertSame('past_due', $sub->fresh()->status->value);
    }

    public function test_free_plan_invoices_are_settled_immediately(): void
    {
        $this->plan('free', 0);
        $sub = $this->subscribe('free');

        $invoice = $sub->invoices()->sole();
        $this->assertSame('paid', $invoice->status->value);
        $this->assertSame(0, $invoice->total_cents);
    }
}
