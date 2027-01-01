<?php

namespace Tests\Feature;

use App\Billing\Collections\PaymentCollector;
use App\Billing\Webhooks\StripeSignature;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\Invoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

class ApiSafetyTest extends TestCase
{
    use RefreshDatabase;

    private function paidInvoice(): Invoice
    {
        config(['billing.tax_rate_bps' => 0, 'billing.auto_collect' => true]);
        $this->plan('starter', 1500);
        $c = Customer::factory()->create(['card_brand' => 'visa', 'card_last4' => '4242']);
        $this->postJson("/api/customers/{$c->id}/subscriptions", ['plan' => 'starter'], $this->auth())->assertCreated();

        return Invoice::sole();
    }

    public function test_a_repeated_refund_request_refunds_once(): void
    {
        $invoice = $this->paidInvoice();
        $headers = $this->auth() + ['Idempotency-Key' => 'refund-1'];
        $url = "/api/invoices/{$invoice->id}/refund";

        $first = $this->postJson($url, ['amount_cents' => 500, 'reason' => 'goodwill'], $headers)->assertOk();
        $again = $this->postJson($url, ['amount_cents' => 500, 'reason' => 'goodwill'], $headers)->assertOk()->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame($first->json(), $again->json());
        $this->assertSame(1, CreditNote::count());

        $this->postJson($url, ['amount_cents' => 900, 'reason' => 'goodwill'], $headers)->assertUnprocessable();
        $this->assertSame(500, $invoice->fresh()->amount_refunded_cents);
    }

    public function test_webhooks_are_refused_until_a_secret_is_set(): void
    {
        config(['billing.stripe.webhook_secret' => null]);
        $payload = json_encode(['id' => 'evt_1', 'type' => 'payment_intent.succeeded']);
        $forged = 't='.time().',v1='.hash_hmac('sha256', time().'.'.$payload, ''); // signed with the empty secret

        $this->call('POST', '/api/webhooks/stripe', [], [], [], ['HTTP_STRIPE_SIGNATURE' => $forged], $payload)->assertStatus(503);
        $this->expectExceptionMessage('No signing secret.');
        StripeSignature::verify($payload, $forged, '', 300, time());
    }

    public function test_without_the_key_nothing_is_revealed(): void
    {
        $c = $this->customer();
        $this->getJson("/api/customers/{$c->id}")->assertUnauthorized();
        $this->getJson('/api/customers/999999')->assertUnauthorized();
    }

    public function test_the_simulated_cards_cannot_run_in_production(): void
    {
        $this->app['env'] = 'production';
        $this->expectException(LogicException::class);
        $this->app->make(PaymentCollector::class);
    }
}
