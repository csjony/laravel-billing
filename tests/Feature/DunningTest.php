<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Subscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Charging the card on file, retrying failed payments, writing off, and refunds. */
class DunningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['billing.tax_rate_bps' => 0, 'billing.auto_collect' => true]);
        $this->travelTo(now()->parse('2026-03-01 10:00:00'));
        $this->plan('starter', 1500);
    }

    private function start(?string $card): array
    {
        $customer = Customer::factory()->create(['card_brand' => 'visa', 'card_last4' => $card]);
        $id = $this->postJson("/api/customers/{$customer->id}/subscriptions", ['plan' => 'starter'], $this->auth())->assertCreated()->json('data.id');
        $sub = Subscription::findOrFail($id);

        return [$sub, $sub->invoices()->sole()];
    }

    private function nightly(string $at): void
    {
        $this->travelTo(now()->parse($at));
        $this->artisan('billing:renew')->assertSuccessful();
    }

    public function test_a_working_card_is_charged_straight_away(): void
    {
        [$sub, $invoice] = $this->start('4242');

        $this->assertSame('paid', $invoice->status->value);
        $this->assertSame(1, $invoice->attempts()->count());
        $this->assertSame('active', $sub->fresh()->status->value);
    }

    public function test_a_failing_card_is_retried_on_schedule_and_recovers(): void
    {
        [$sub, $invoice] = $this->start('9995'); // fails twice, then works

        $this->assertSame('open', $invoice->status->value);
        $this->assertSame('past_due', $sub->fresh()->status->value);
        $this->assertSame('2026-03-04', $invoice->next_attempt_at->toDateString());

        $this->nightly('2026-03-04 10:00:00');
        $invoice->refresh();
        $this->assertSame(2, $invoice->attempt_count);
        $this->assertSame('2026-03-09', $invoice->next_attempt_at->toDateString());

        $this->nightly('2026-03-09 10:00:00');
        $this->assertSame('paid', $invoice->fresh()->status->value);
        $this->assertSame('active', $sub->fresh()->status->value);
        $this->assertSame(['new', 'payment_failed', 'payment_recovered'], $sub->events()->orderBy('id')->pluck('type')->all());
    }

    public function test_after_the_last_retry_the_invoice_is_written_off_and_the_subscription_ends(): void
    {
        [$sub, $invoice] = $this->start('0002'); // always declined

        foreach (['2026-03-04', '2026-03-09', '2026-03-16'] as $day) {
            $this->nightly("$day 10:00:00");
        }
        $this->assertSame('uncollectible', $invoice->fresh()->status->value);
        $this->assertSame(4, $invoice->fresh()->attempt_count);
        $sub->refresh();
        $this->assertSame('canceled', $sub->status->value);
        $this->assertSame('payment_failed', $sub->cancel_reason);
        $this->assertSame(0, $sub->mrr_cents);
        $this->assertSame(['new', 'payment_failed', 'churn'], $sub->events()->orderBy('id')->pluck('type')->all());
    }

    public function test_a_new_card_and_a_manual_retry_settle_the_invoice(): void
    {
        [$sub, $invoice] = $this->start('0069'); // expired

        $this->putJson("/api/customers/{$sub->customer_id}/card", ['brand' => 'visa', 'last4' => '4242'], $this->auth())->assertOk();
        $this->postJson("/api/invoices/{$invoice->id}/retry", [], $this->auth())->assertOk()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.attempts.0.failure_code', 'expired_card')
            ->assertJsonPath('data.attempts.1.status', 'succeeded');

        $this->postJson("/api/invoices/{$invoice->id}/retry", [], $this->auth())->assertUnprocessable();
    }

    public function test_refunds_are_credit_notes_and_cannot_exceed_what_was_paid(): void
    {
        [, $invoice] = $this->start('4242');

        $this->postJson("/api/invoices/{$invoice->id}/refund", ['amount_cents' => 500, 'reason' => 'service_issue', 'memo' => 'Outage'], $this->auth())->assertOk()
            ->assertJsonPath('data.amount_refunded_cents', 500)
            ->assertJsonPath('data.credit_notes.0.memo', 'Outage');
        $this->assertMatchesRegularExpression('/^CN-2026-\d{5}$/', $invoice->creditNotes()->sole()->number);

        $this->postJson("/api/invoices/{$invoice->id}/refund", ['amount_cents' => 1001, 'reason' => 'goodwill'], $this->auth())
            ->assertUnprocessable()->assertJsonPath('message', 'The refund must be between 0.01 and 10.00.');
        $this->postJson("/api/invoices/{$invoice->id}/refund", ['amount_cents' => 1000, 'reason' => 'goodwill'], $this->auth())->assertOk();
        $this->assertSame(1500, Invoice::find($invoice->id)->amount_refunded_cents);
    }

    public function test_invoice_views_count_what_needs_attention(): void
    {
        $this->start('4242');
        $this->start('0002');

        $this->getJson('/api/invoices?view=retrying', $this->auth())->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('counts.retrying', 1)
            ->assertJsonPath('counts.paid', 1);
    }
}
