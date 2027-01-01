<?php

namespace Tests\Feature;

use App\Billing\Collections\ChargeResult;
use App\Billing\Collections\DunningService;
use App\Billing\Collections\PaymentCollector;
use App\Billing\ProviderUnavailable;
use App\Billing\SubscriptionService;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\PaymentAttempt;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/** What happens when charging a card goes wrong half way: crashes, lost answers and races. */
class SafeCollectionTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> the idempotency keys the card network saw, one per call */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['billing.tax_rate_bps' => 0, 'billing.auto_collect' => true]);
        $this->travelTo(now()->parse('2026-03-01 10:00:00'));
        $this->plan('starter', 1500);
    }

    /** A card network that does what the test says. */
    private function cards(Closure $behave): void
    {
        $this->app->instance(PaymentCollector::class, new class($behave, $this->calls) implements PaymentCollector
        {
            public function __construct(private Closure $behave, private array &$calls) {}

            public function charge(Invoice $invoice, PaymentAttempt $attempt): ChargeResult
            {
                $this->calls[] = $attempt->idempotency_key;

                return ($this->behave)($invoice, $attempt, count($this->calls));
            }
        });
    }

    private function subscribe(): Invoice
    {
        $customer = Customer::factory()->create(['card_brand' => 'visa', 'card_last4' => '4242']);
        $this->postJson("/api/customers/{$customer->id}/subscriptions", ['plan' => 'starter'], $this->auth())->assertCreated();

        return $customer->invoices()->sole();
    }

    public function test_no_transaction_is_open_while_the_card_is_charged(): void
    {
        $outside = DB::transactionLevel(); // the test's own
        $during = null;
        $this->cards(function () use (&$during) {
            $during = DB::transactionLevel();

            return ChargeResult::succeeded('pi_1');
        });

        $this->assertSame('paid', $this->subscribe()->status->value);
        $this->assertSame($outside, $during);
    }

    public function test_a_lost_answer_is_looked_up_with_the_same_key_and_charges_once(): void
    {
        $this->cards(fn ($i, $a, int $call) => $call === 1 ? throw new ProviderUnavailable('timeout') : ChargeResult::succeeded('pi_1'));
        $invoice = $this->subscribe();
        $this->assertSame('open', $invoice->status->value);
        $this->assertSame('processing', $invoice->attempts()->sole()->status);

        // Nobody starts a second charge while the first has no answer.
        $this->artisan('billing:renew')->assertSuccessful();
        $this->postJson("/api/invoices/{$invoice->id}/retry", [], $this->auth())->assertUnprocessable();
        $this->assertCount(1, $this->calls);

        $this->travel(15)->minutes();
        $this->artisan('billing:renew')->assertSuccessful();
        $this->assertSame('paid', $invoice->fresh()->status->value);
        $this->assertCount(2, $this->calls);
        $this->assertSame($this->calls[0], $this->calls[1]);
        $this->assertSame(1, $invoice->attempts()->count());
    }

    public function test_an_answer_lost_for_a_day_waits_for_a_person_instead_of_charging_again(): void
    {
        $this->cards(fn () => throw new ProviderUnavailable('timeout'));
        $invoice = $this->subscribe();

        $this->travel(25)->hours();
        $this->artisan('billing:renew')->assertSuccessful();
        $this->artisan('billing:renew')->assertSuccessful();
        $this->assertCount(1, $this->calls);
        $attempt = $invoice->attempts()->sole();
        $this->assertSame('unknown', $attempt->status);

        $this->artisan('billing:resolve-charge', ['attempt' => $attempt->id, 'outcome' => 'paid', '--ref' => 'pi_9'])->assertSuccessful();
        $this->assertSame('paid', $invoice->fresh()->status->value);
        $this->assertSame('pi_9', $attempt->fresh()->provider_ref);
    }

    public function test_two_workers_on_the_same_invoice_charge_it_once(): void
    {
        config(['billing.auto_collect' => false]);
        $invoice = $this->subscribe();
        // While the first worker's charge is in the air, a second worker runs the whole job.
        $this->cards(function () {
            app(DunningService::class)->collectNew(CarbonImmutable::now());

            return ChargeResult::failed('card_declined');
        });

        app(DunningService::class)->collectNew(CarbonImmutable::now());
        $this->assertCount(1, $this->calls);
        // The second worker made its list before the decline; the invoice isn't due any more.
        app(DunningService::class)->collect($invoice, CarbonImmutable::now());
        $this->assertCount(1, $this->calls);
        $this->assertSame(1, $invoice->fresh()->attempt_count);
    }

    public function test_signing_up_charges_only_that_customer(): void
    {
        config(['billing.auto_collect' => false]);
        $other = $this->subscribe();
        config(['billing.auto_collect' => true]);

        $this->assertSame('paid', $this->subscribe()->status->value);
        $this->assertSame('open', $other->fresh()->status->value);
    }

    public function test_one_broken_invoice_does_not_stop_the_run_and_is_reported(): void
    {
        config(['billing.auto_collect' => false]);
        $bad = $this->subscribe();
        $good = $this->subscribe();
        config(['billing.auto_collect' => true]);
        $this->cards(fn (Invoice $i) => $i->id === $bad->id ? throw new RuntimeException('boom') : ChargeResult::succeeded());

        $this->artisan('billing:renew')->assertFailed();
        $this->assertSame('paid', $good->fresh()->status->value);
    }

    public function test_one_broken_renewal_does_not_stop_the_others(): void
    {
        $bad = $this->subscribe()->subscription;
        $good = $this->subscribe()->subscription;
        // A leftover invoice for the next period makes this renewal break its unique index.
        DB::table('invoices')->insert(['customer_id' => $bad->customer_id, 'subscription_id' => $bad->id, 'reason' => 'subscription_cycle', 'status' => 'void', 'currency' => 'USD',
            'subtotal_cents' => 0, 'tax_cents' => 0, 'total_cents' => 0, 'period_start' => $bad->current_period_end, 'period_end' => $bad->current_period_end->addMonth(), 'due_at' => now()]);

        $this->travelTo($bad->current_period_end->addHour());
        $service = app(SubscriptionService::class);
        $this->assertSame(1, $service->renewDue(CarbonImmutable::now()));
        $this->assertSame(1, $service->errors);
        $this->assertSame(2, $good->invoices()->count());
        $this->assertSame('2026-04-01', $bad->fresh()->current_period_end->toDateString());
    }

    public function test_a_refused_request_is_not_the_customers_failed_payment(): void
    {
        $this->cards(fn ($i, $a, int $call) => $call === 1 ? ChargeResult::notSent('provider_refused') : ChargeResult::succeeded());
        $invoice = $this->subscribe();
        $this->assertSame(0, $invoice->attempt_count);
        $this->assertSame('active', $invoice->subscription->status->value);

        $this->artisan('billing:renew')->assertSuccessful();
        $this->assertSame('paid', $invoice->fresh()->status->value);
    }

    public function test_pressing_charge_now_does_not_bring_the_cancellation_forward(): void
    {
        $this->cards(fn () => ChargeResult::failed('card_declined'));
        $invoice = $this->subscribe();
        $next = $invoice->next_attempt_at;
        for ($i = 0; $i < 5; $i++) {
            $this->postJson("/api/invoices/{$invoice->id}/retry", [], $this->auth())->assertOk()->assertJsonPath('data.status', 'open');
        }
        $this->assertEquals($next, $invoice->fresh()->next_attempt_at);
        $this->assertSame('past_due', $invoice->subscription->fresh()->status->value);
    }

    public function test_canceling_during_a_charge_that_works_leaves_the_invoice_paid(): void
    {
        $this->cards(function (Invoice $i) {
            app(SubscriptionService::class)->cancel($i->subscription, false, CarbonImmutable::now());

            return ChargeResult::succeeded('pi_1');
        });
        $invoice = $this->subscribe();
        $this->assertSame('paid', $invoice->status->value); // the money was taken, so it isn't void
        $this->assertSame('canceled', $invoice->subscription->status->value);
    }

    public function test_canceling_during_a_charge_that_fails_voids_the_invoice(): void
    {
        $this->cards(function (Invoice $i) {
            app(SubscriptionService::class)->cancel($i->subscription, false, CarbonImmutable::now());

            return ChargeResult::failed('card_declined');
        });
        $this->assertSame('void', $this->subscribe()->status->value);
    }

    public function test_the_database_keeps_the_rules_even_when_code_does_not(): void
    {
        $invoice = $this->subscribe();
        $sub = Subscription::sole();
        $broken = [
            'a refund over the total' => fn () => DB::table('invoices')->where('id', $invoice->id)->update(['amount_refunded_cents' => 1501]),
            'a total that does not add up' => fn () => DB::table('invoices')->where('id', $invoice->id)->update(['total_cents' => 1]),
            'a second live subscription' => fn () => DB::table('subscriptions')->insert(collect($sub->getAttributes())->except('id')->all()),
            'deleting a customer with invoices' => fn () => DB::table('customers')->delete($invoice->customer_id),
        ];
        foreach ($broken as $what => $write) {
            try {
                DB::transaction($write);
                $this->fail("The database allowed $what.");
            } catch (QueryException $e) {
                $this->assertStringStartsWith('23', (string) $e->getCode(), $what);
            }
        }
    }
}
