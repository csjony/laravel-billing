<?php

namespace Tests\Feature;

use App\Billing\Webhooks\StripeSignature;
use App\Models\Customer;
use App\Models\Invoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Saved cards, charges while the customer is away, and refunds, against Stripe's API (faked HTTP). */
class StripeCardsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['billing.tax_rate_bps' => 0, 'billing.auto_collect' => true, 'billing.collector' => 'stripe']);
        $this->plan('starter', 1500);
    }

    private function subscribe(array $customer = ['stripe_customer_id' => 'cus_1', 'stripe_payment_method_id' => 'pm_1']): Invoice
    {
        $c = Customer::factory()->create($customer);
        $this->postJson("/api/customers/{$c->id}/subscriptions", ['plan' => 'starter'], $this->auth())->assertCreated();

        return $c->invoices()->sole();
    }

    private function deliver(string $type, array $intent, string $id): string
    {
        $payload = json_encode(['id' => $id, 'type' => $type, 'created' => time(), 'data' => ['object' => $intent]]);

        return $this->call('POST', '/api/webhooks/stripe', [], [], [], ['HTTP_STRIPE_SIGNATURE' => StripeSignature::sign($payload, 'whsec_test', time())], $payload)
            ->assertOk()->json('outcome');
    }

    public function test_saves_a_card_without_seeing_it(): void
    {
        Http::fake([
            '*/customers' => Http::response(['id' => 'cus_9']),
            '*/setup_intents' => Http::response(['id' => 'seti_1', 'client_secret' => 'seti_1_secret', 'status' => 'requires_payment_method']),
            '*/setup_intents/seti_1*' => Http::response(['id' => 'seti_1', 'status' => 'succeeded', 'customer' => 'cus_9', 'payment_method' => ['id' => 'pm_9', 'card' => ['brand' => 'visa', 'last4' => '4242']]]),
            '*/setup_intents/seti_2*' => Http::response(['id' => 'seti_2', 'status' => 'succeeded', 'customer' => 'cus_other', 'payment_method' => ['id' => 'pm_x', 'card' => ['brand' => 'visa', 'last4' => '1111']]]),
        ]);
        $c = $this->customer();
        $this->postJson("/api/customers/{$c->id}/setup-intent", [], $this->auth())->assertOk()->assertJsonPath('client_secret', 'seti_1_secret');

        // Somebody else's card, or plain digits, are refused.
        $this->putJson("/api/customers/{$c->id}/card", ['setup_intent' => 'seti_2'], $this->auth())->assertUnprocessable();
        $this->putJson("/api/customers/{$c->id}/card", ['brand' => 'visa', 'last4' => '4242'], $this->auth())->assertUnprocessable();

        $this->putJson("/api/customers/{$c->id}/card", ['setup_intent' => 'seti_1'], $this->auth())->assertOk()->assertJsonPath('data.card.last4', '4242');
        $this->assertSame('pm_9', $c->fresh()->stripe_payment_method_id);
    }

    public function test_charges_the_saved_card_while_the_customer_is_away(): void
    {
        Http::fake(['*/payment_intents' => Http::response(['id' => 'pi_1', 'status' => 'succeeded'])]);
        $invoice = $this->subscribe();

        $this->assertSame('paid', $invoice->status->value);
        $attempt = $invoice->attempts()->sole();
        $this->assertSame('pi_1', $attempt->provider_ref);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r->hasHeader('Idempotency-Key', $attempt->idempotency_key)
            && $r['amount'] === 1500 && $r['off_session'] === 'true' && $r['confirm'] === 'true' && $r['payment_method'] === 'pm_1');

        // Stripe's webhook brings the same news and changes nothing.
        $intent = ['id' => 'pi_1', 'amount_received' => 1500, 'currency' => 'usd', 'metadata' => ['invoice_id' => (string) $invoice->id, 'attempt_id' => (string) $attempt->id]];
        $this->assertSame('already_paid', $this->deliver('payment_intent.succeeded', $intent, 'evt_1'));
        $this->assertSame(1, $invoice->attempts()->count());
    }

    public function test_a_decline_schedules_a_retry_with_the_banks_reason(): void
    {
        Http::fake(['*/payment_intents' => Http::response(['error' => ['type' => 'card_error', 'code' => 'card_declined', 'decline_code' => 'insufficient_funds', 'payment_intent' => ['id' => 'pi_1']]], 402)]);
        $invoice = $this->subscribe();

        $this->assertSame('open', $invoice->status->value);
        $this->assertNotNull($invoice->next_attempt_at);
        $this->assertSame('insufficient_funds', $invoice->attempts()->sole()->failure_code);
        $this->assertSame('past_due', $invoice->subscription->status->value);
    }

    public function test_the_webhook_settles_a_charge_whose_response_was_lost(): void
    {
        Http::fake(['*/payment_intents' => Http::response('', 502)]);
        $invoice = $this->subscribe();
        $attempt = $invoice->attempts()->sole();
        $this->assertSame('processing', $attempt->status);

        $intent = ['id' => 'pi_1', 'amount_received' => 1500, 'currency' => 'usd', 'metadata' => ['invoice_id' => (string) $invoice->id, 'attempt_id' => (string) $attempt->id]];
        $this->assertSame('invoice_paid', $this->deliver('payment_intent.succeeded', $intent, 'evt_1'));
        $this->assertSame('paid', $invoice->fresh()->status->value);
        $this->assertSame('succeeded', $attempt->fresh()->status);
    }

    public function test_a_bad_api_key_does_not_cancel_customers(): void
    {
        Http::fake(['*/payment_intents' => Http::response(['error' => ['type' => 'invalid_request_error']], 401)]);
        $invoice = $this->subscribe();
        $this->assertSame('not_sent', $invoice->attempts()->sole()->status);
        $this->assertSame(0, $invoice->attempt_count);
        $this->assertSame('active', $invoice->subscription->status->value);
    }

    public function test_an_invoice_the_customer_is_paying_is_not_charged_as_well(): void
    {
        config(['billing.auto_collect' => false]);
        $invoice = $this->subscribe();
        $invoice->update(['stripe_payment_intent_id' => 'pi_page']);
        config(['billing.auto_collect' => true]);
        Http::fake([
            '*/payment_intents/pi_page/cancel' => Http::sequence()
                ->push(['error' => ['type' => 'invalid_request_error', 'code' => 'payment_intent_unexpected_state']], 400)
                ->push(['id' => 'pi_page', 'status' => 'canceled']),
            '*/payment_intents/pi_page' => Http::response(['id' => 'pi_page', 'status' => 'processing']),
            '*/payment_intents' => Http::response(['id' => 'pi_card', 'status' => 'succeeded']),
        ]);

        $this->artisan('billing:renew')->assertSuccessful();
        $this->assertSame('open', $invoice->fresh()->status->value);
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/payment_intents'));

        $this->artisan('billing:renew')->assertSuccessful(); // the page's payment could be closed this time
        $this->assertSame('paid', $invoice->fresh()->status->value);
    }

    public function test_opening_the_payment_page_again_continues_the_same_payment(): void
    {
        config(['billing.auto_collect' => false]);
        $invoice = $this->subscribe();
        $invoice->update(['stripe_payment_intent_id' => 'pi_page']);
        Http::fake(['*/payment_intents/pi_page' => Http::sequence()
            ->push(['id' => 'pi_page', 'client_secret' => 's', 'status' => 'requires_payment_method'])
            ->push(['id' => 'pi_page', 'client_secret' => 's', 'status' => 'succeeded'])]);

        $this->postJson("/api/invoices/{$invoice->id}/pay", [], $this->auth())->assertOk()->assertJsonPath('payment_intent_id', 'pi_page');
        $this->postJson("/api/invoices/{$invoice->id}/pay", [], $this->auth())->assertUnprocessable();
        Http::assertNotSent(fn (Request $r) => $r->method() === 'POST');
    }

    public function test_money_that_arrives_twice_is_put_on_record(): void
    {
        Http::fake(['*/payment_intents' => Http::response(['id' => 'pi_1', 'status' => 'succeeded'])]);
        $invoice = $this->subscribe();
        $intent = ['id' => 'pi_page', 'amount_received' => 1500, 'currency' => 'usd', 'metadata' => ['invoice_id' => (string) $invoice->id]];
        $this->assertSame('paid_twice', $this->deliver('payment_intent.succeeded', $intent, 'evt_2'));
        $this->assertSame(2, $invoice->attempts()->where('status', 'succeeded')->count());
    }

    public function test_a_refund_goes_back_through_stripe_once(): void
    {
        Http::fake([
            '*/payment_intents' => Http::response(['id' => 'pi_1', 'status' => 'succeeded']),
            '*/refunds' => Http::sequence()->push('', 500)->push(['id' => 're_1', 'status' => 'succeeded']),
        ]);
        $invoice = $this->subscribe();

        $this->postJson("/api/invoices/{$invoice->id}/refund", ['amount_cents' => 500, 'reason' => 'goodwill'], $this->auth())
            ->assertOk()->assertJsonPath('data.credit_notes.0.status', 'pending');
        $this->assertSame(0, $invoice->subscription->events()->where('type', 'refunded')->count());

        $this->travel(15)->minutes();
        $this->artisan('billing:renew')->assertSuccessful();
        $note = $invoice->creditNotes()->sole();
        $this->assertSame(['succeeded', 're_1'], [$note->status, $note->provider_ref]);
        $this->assertSame(1, $invoice->subscription->events()->where('type', 'refunded')->count());
        $keys = Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/refunds'))->map(fn ($pair) => $pair[0]->header('Idempotency-Key')[0]);
        $this->assertSame(["credit-note-{$note->id}", "credit-note-{$note->id}"], $keys->values()->all());
    }

    public function test_a_refused_refund_frees_the_amount_again(): void
    {
        Http::fake([
            '*/payment_intents' => Http::response(['id' => 'pi_1', 'status' => 'succeeded']),
            '*/refunds' => Http::response(['error' => ['type' => 'invalid_request_error', 'code' => 'charge_disputed']], 400),
        ]);
        $invoice = $this->subscribe();

        $this->postJson("/api/invoices/{$invoice->id}/refund", ['amount_cents' => 1500, 'reason' => 'goodwill'], $this->auth())
            ->assertUnprocessable()->assertJsonPath('message', 'The payment provider refused the request.');
        $this->assertSame(0, $invoice->fresh()->amount_refunded_cents);
        $this->assertSame('failed', $invoice->creditNotes()->sole()->status);
    }
}
