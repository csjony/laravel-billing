<?php

namespace Tests\Feature;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Metrics;
use App\Billing\SubscriptionService;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

    /**
     * The simulated history must obey the same rules as the API: every MRR figure can be
     * rebuilt from the events, every invoice adds up, and every payment has a record.
     */
    public function test_the_simulated_history_is_consistent(): void
    {
        config(['billing.demo' => true]);
        $this->artisan('billing:demo')->assertSuccessful();
        $this->artisan('billing:demo')->assertSuccessful(); // starts over, no duplicates
        $now = CarbonImmutable::now();

        $this->assertGreaterThan(150, Customer::count());
        $this->assertGreaterThan(80, Subscription::where('status', SubscriptionStatus::Active)->count());
        $this->assertGreaterThan(0, Subscription::where('status', SubscriptionStatus::Trialing)->count());
        $this->assertGreaterThan(0, Subscription::where('status', SubscriptionStatus::Canceled)->count());
        $this->assertGreaterThan(0, DB::table('credit_notes')->count());

        // MRR: each subscription's events add up to its MRR, and that MRR is what its plan, seats and discount say.
        $bad = DB::select('select s.id from subscriptions s left join subscription_events e on e.subscription_id = s.id
            group by s.id having s.mrr_cents <> coalesce(sum(e.mrr_delta_cents), 0)');
        $this->assertSame([], $bad);
        foreach (Subscription::with('plan', 'coupon')->get() as $sub) {
            $this->assertSame(SubscriptionService::mrrAt($sub, $sub->current_period_start), $sub->mrr_cents, "subscription {$sub->id}");
        }
        $mrr = (int) Subscription::sum('mrr_cents');
        $this->assertSame($mrr, app(Metrics::class)->mrrAt($now));
        $this->assertGreaterThan(5_000_00, $mrr);

        // Invoices add up and paid ones were paid by a recorded charge.
        foreach (Invoice::with('lines', 'attempts', 'creditNotes')->get() as $invoice) {
            $this->assertSame($invoice->lines->sum('amount_cents'), $invoice->subtotal_cents, $invoice->number);
            $this->assertSame($invoice->subtotal_cents + $invoice->tax_cents, $invoice->total_cents, $invoice->number);
            $this->assertSame($invoice->creditNotes->sum('amount_cents'), $invoice->amount_refunded_cents, $invoice->number);
            $this->assertLessThanOrEqual($invoice->total_cents, $invoice->amount_refunded_cents);
            if ($invoice->status === InvoiceStatus::Paid && $invoice->total_cents > 0) {
                $this->assertSame(1, $invoice->attempts->where('status', 'succeeded')->count(), $invoice->number);
            }
            $this->assertLessThanOrEqual(1 + count(config('billing.retry_days')), $invoice->attempts->count());
        }

        // Retries are under way, and one live subscription per customer.
        $this->assertGreaterThan(0, Invoice::where('status', InvoiceStatus::Open)->where('attempt_count', '>', 0)->count());
        $this->assertSame([], DB::select("select customer_id from subscriptions where status <> 'canceled' group by 1 having count(*) > 1"));
    }

    public function test_serves_the_console_and_its_dashboard(): void
    {
        config(['billing.demo' => true]);
        $this->artisan('billing:demo')->assertSuccessful();

        $dash = $this->getJson('/api/dashboard', $this->auth())->assertOk();
        $this->assertCount(12, $dash->json('months'));
        $this->assertSame((int) Subscription::sum('mrr_cents'), $dash->json('overview.mrr_cents'));
        $this->assertNotEmpty($dash->json('activity'));

        $customers = $this->getJson('/api/customers?status=active', $this->auth())->assertOk();
        $this->assertSame('active', $customers->json('data.0.subscription.status'));
        $this->assertGreaterThan(0, $customers->json('counts.active'));

        $this->get('/demo/config')->assertOk()->assertJsonPath('api_key', config('billing.api_key'));
        $this->get('/')->assertOk()->assertSee('Lumen Notes');
    }
}
