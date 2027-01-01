<?php

namespace Tests\Feature;

use App\Billing\Metrics;
use App\Models\Coupon;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\SubscriptionEvent;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Trials, per-seat plans, coupons and the MRR history they write. */
class GrowthBillingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['billing.tax_rate_bps' => 0]);
        $this->travelTo(now()->parse('2026-03-01 10:00:00'));
    }

    private function seatPlan(string $code = 'team', int $price = 1200, int $trial = 0, int $tier = 2): Plan
    {
        return Plan::factory()->create(['code' => $code, 'name' => ucfirst($code), 'price_cents' => $price, 'per_seat' => true, 'trial_days' => $trial, 'tier' => $tier]);
    }

    private function start(string $plan, array $body = []): Subscription
    {
        $customer = $this->customer();
        $id = $this->postJson("/api/customers/{$customer->id}/subscriptions", ['plan' => $plan] + $body, $this->auth())->assertCreated()->json('data.id');

        return Subscription::findOrFail($id);
    }

    private function types(Subscription $sub): array
    {
        return $sub->events()->orderBy('id')->pluck('type')->all();
    }

    public function test_a_trial_is_free_and_converts_to_paying_at_its_end(): void
    {
        $this->seatPlan('team', 1200, 14);
        $sub = $this->start('team', ['seats' => 3]);

        $this->assertSame('trialing', $sub->status->value);
        $this->assertSame(0, $sub->invoices()->count());
        $this->assertSame(0, $sub->mrr_cents);
        $this->assertSame('2026-03-15', $sub->trial_ends_at->toDateString());

        $this->travelTo(now()->parse('2026-03-15 10:00:01'));
        $this->artisan('billing:renew')->assertSuccessful();

        $sub->refresh();
        $this->assertSame('active', $sub->status->value);
        $this->assertSame(3600, $sub->mrr_cents);
        $this->assertSame(3600, $sub->invoices()->sole()->total_cents);
        $this->assertSame('2026-04-15', $sub->current_period_end->toDateString());
        $this->assertSame(['trial_started', 'new'], $this->types($sub));
    }

    public function test_canceling_during_a_trial_ends_it_without_a_charge(): void
    {
        $this->seatPlan('team', 1200, 14);
        $sub = $this->start('team');

        $this->postJson("/api/subscriptions/{$sub->id}/cancel", ['reason' => 'not_using'], $this->auth())->assertOk()
            ->assertJsonPath('data.status', 'canceled');
        $this->assertSame(['trial_started', 'trial_expired'], $this->types($sub));
        $this->assertSame(0, $sub->invoices()->count());
    }

    public function test_adding_seats_is_prorated_now_and_removing_seats_waits_for_renewal(): void
    {
        $this->seatPlan('team', 1000);
        $sub = $this->start('team', ['seats' => 4, 'trial' => false]); // March: 31 days

        $this->travelTo(now()->parse('2026-03-16 22:00:00')); // half the period left
        $res = $this->postJson("/api/subscriptions/{$sub->id}/seats", ['seats' => 6], $this->auth())->assertOk();
        $this->assertSame(1000, $res->json('invoice.total_cents')); // 2 seats × $10 × 1/2
        $this->assertSame(6000, $sub->fresh()->mrr_cents);

        $this->postJson("/api/subscriptions/{$sub->id}/seats", ['seats' => 2], $this->auth())->assertOk()
            ->assertJsonPath('subscription.quantity', 6)
            ->assertJsonPath('subscription.pending_quantity', 2);

        $this->travelTo(now()->parse('2026-04-01 10:00:01'));
        $this->artisan('billing:renew')->assertSuccessful();
        $sub->refresh();
        $this->assertSame(2, $sub->quantity);
        $this->assertSame(2000, $sub->mrr_cents);
        $this->assertSame(['new', 'seats_added', 'seats_removed'], $this->types($sub));
        $this->assertSame([4000, 2000, -4000], $sub->events()->orderBy('id')->pluck('mrr_delta_cents')->all());
    }

    public function test_a_repeating_coupon_discounts_three_invoices_then_ends(): void
    {
        $this->seatPlan('team', 1000);
        Coupon::create(['code' => 'LAUNCH25', 'name' => 'Launch', 'percent_off' => 25, 'duration' => 'repeating', 'duration_months' => 3, 'max_redemptions' => 1]);
        $sub = $this->start('team', ['seats' => 2, 'trial' => false, 'coupon' => 'LAUNCH25']);

        $this->assertSame(1500, $sub->invoices()->sole()->total_cents);
        $this->assertSame(500, $sub->invoices()->sole()->discount_cents);
        $this->assertSame(1500, $sub->mrr_cents);

        foreach (['2026-04-01', '2026-05-01', '2026-06-01'] as $day) {
            $this->travelTo(now()->parse("$day 10:00:01"));
            $this->artisan('billing:renew')->assertSuccessful();
        }
        $this->assertSame([1500, 1500, 1500, 2000], $sub->invoices()->orderBy('id')->pluck('total_cents')->all());
        $this->assertSame(2000, $sub->fresh()->mrr_cents);
        $this->assertSame(['new', 'discount_ended'], $this->types($sub));

        // Used up: max one redemption.
        $other = $this->customer();
        $this->postJson("/api/customers/{$other->id}/subscriptions", ['plan' => 'team', 'coupon' => 'LAUNCH25'], $this->auth())
            ->assertUnprocessable()->assertJsonPath('message', 'This coupon can no longer be used.');
    }

    public function test_an_upgrade_credits_what_was_paid_not_the_list_price(): void
    {
        $this->plan('starter', 2000);
        $this->plan('pro', 4000);
        Coupon::create(['code' => 'HALF', 'name' => 'Half', 'percent_off' => 50, 'duration' => 'forever']);
        Coupon::create(['code' => 'FIRST', 'name' => 'First', 'percent_off' => 50, 'duration' => 'once']);
        $always = $this->start('starter', ['coupon' => 'HALF']); // paid 1000
        $once = $this->start('starter', ['coupon' => 'FIRST']); // paid 1000
        $late = $this->start('starter'); // paid 2000, discount from the next invoice
        $this->postJson("/api/subscriptions/{$late->id}/coupon", ['coupon' => 'HALF'], $this->auth())->assertOk();

        $this->travelTo(now()->parse('2026-03-16 22:00:00')); // half the period left
        $lines = fn (Subscription $sub) => array_column($this->postJson("/api/subscriptions/{$sub->id}/change-plan", ['plan' => 'pro'], $this->auth())->assertOk()->json('invoice.lines'), 'amount_cents');
        $this->assertSame([-500, 1000], $lines($always));
        $this->assertSame([-500, 2000], $lines($once)); // the discount was for the first invoice only
        $this->assertSame([-1000, 2000], $lines($late));
    }

    public function test_added_seats_get_the_running_discount(): void
    {
        $this->seatPlan('team', 1000);
        Coupon::create(['code' => 'HALF', 'name' => 'Half', 'percent_off' => 50, 'duration' => 'forever']);
        $sub = $this->start('team', ['seats' => 2, 'coupon' => 'HALF']);
        $this->travelTo(now()->parse('2026-03-16 22:00:00'));
        $this->postJson("/api/subscriptions/{$sub->id}/seats", ['seats' => 6], $this->auth())->assertOk()->assertJsonPath('invoice.total_cents', 1000);
        // Twice in one second is two invoices, not a server error.
        $this->postJson("/api/subscriptions/{$sub->id}/seats", ['seats' => 8], $this->auth())->assertOk()->assertJsonPath('invoice.total_cents', 500);
    }

    public function test_choosing_the_current_plan_takes_back_a_scheduled_downgrade(): void
    {
        $this->plan('starter', 1500);
        $this->plan('pro', 4000);
        $sub = $this->start('pro');
        $this->postJson("/api/subscriptions/{$sub->id}/change-plan", ['plan' => 'starter'], $this->auth())->assertOk();
        $this->assertNotNull($sub->fresh()->pending_plan_id);
        $this->postJson("/api/subscriptions/{$sub->id}/change-plan", ['plan' => 'pro'], $this->auth())->assertOk();
        $this->assertNull($sub->fresh()->pending_plan_id);
        $this->postJson("/api/subscriptions/{$sub->id}/change-plan", ['plan' => 'pro'], $this->auth())->assertUnprocessable();
    }

    public function test_upgrading_from_a_flat_plan_to_seats_is_an_expansion(): void
    {
        $this->plan('starter', 1500);
        $this->seatPlan('team', 1200);
        $sub = $this->start('starter', ['trial' => false]);

        $this->postJson("/api/subscriptions/{$sub->id}/change-plan", ['plan' => 'team', 'seats' => 4], $this->auth())->assertOk()
            ->assertJsonPath('subscription.plan.code', 'team')
            ->assertJsonPath('subscription.quantity', 4);
        $this->assertSame(4800, $sub->fresh()->mrr_cents);

        $moves = app(Metrics::class)->movements(CarbonImmutable::parse('2026-03-01'), CarbonImmutable::parse('2026-03-31'));
        $this->assertSame(['new' => 1500, 'expansion' => 3300, 'reactivation' => 0, 'contraction' => 0, 'churn' => 0], $moves);
    }

    public function test_churn_and_reactivation_are_counted_and_mrr_rebuilds_for_any_day(): void
    {
        $this->plan('starter', 1500);
        $sub = $this->start('starter', ['trial' => false]);
        $this->postJson("/api/subscriptions/{$sub->id}/cancel", ['at_period_end' => true, 'reason' => 'too_expensive'], $this->auth())->assertOk();

        $this->travelTo(now()->parse('2026-04-01 10:00:01'));
        $this->artisan('billing:renew')->assertSuccessful();
        $this->assertSame('canceled', $sub->fresh()->status->value);

        $this->travelTo(now()->parse('2026-05-10 09:00:00'));
        $this->postJson("/api/customers/{$sub->customer_id}/subscriptions", ['plan' => 'starter'], $this->auth())->assertCreated()
            ->assertJsonPath('data.status', 'active'); // no second trial

        $metrics = app(Metrics::class);
        $this->assertSame(1500, $metrics->mrrAt(CarbonImmutable::parse('2026-03-20')));
        $this->assertSame(0, $metrics->mrrAt(CarbonImmutable::parse('2026-04-20')));
        $this->assertSame(1500, $metrics->mrrAt(CarbonImmutable::parse('2026-05-20')));
        $this->assertSame(['new', 'cancel_scheduled', 'churn', 'reactivation'], SubscriptionEvent::orderBy('id')->pluck('type')->all());
    }
}
