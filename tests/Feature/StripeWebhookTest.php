<?php

namespace Tests\Feature;

use App\Billing\Webhooks\StripeSignature;
use App\Models\Invoice;
use App\Models\WebhookEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class StripeWebhookTest extends TestCase
{
    use RefreshDatabase;

    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->plan('starter', 900);
        $customer = $this->customer();
        $this->postJson("/api/customers/{$customer->id}/subscriptions", ['plan' => 'starter'], $this->auth());
        $this->invoice = Invoice::sole();
        $this->invoice->update(['stripe_payment_intent_id' => 'pi_123']);
    }

    private function deliver(array $event, ?string $signature = null): TestResponse
    {
        $payload = json_encode($event);
        $signature ??= StripeSignature::sign($payload, 'whsec_test', time());

        return $this->call('POST', '/api/webhooks/stripe', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $signature,
        ], $payload);
    }

    private function event(string $type, array $intent = [], string $id = 'evt_1'): array
    {
        return [
            'id' => $id,
            'type' => $type,
            'created' => time(),
            'data' => ['object' => $intent + ['id' => 'pi_123', 'amount_received' => 1080, 'currency' => 'usd']],
        ];
    }

    public function test_rejects_a_bad_signature(): void
    {
        $this->deliver($this->event('payment_intent.succeeded'), 't='.time().',v1=forged')->assertStatus(400);
        $this->assertSame('open', $this->invoice->fresh()->status->value);
        $this->assertSame(0, WebhookEvent::count());
    }

    public function test_payment_succeeded_marks_the_invoice_paid(): void
    {
        $this->deliver($this->event('payment_intent.succeeded'))->assertOk()->assertJson(['outcome' => 'invoice_paid']);

        $invoice = $this->invoice->fresh();
        $this->assertSame('paid', $invoice->status->value);
        $this->assertNotNull($invoice->paid_at);
    }

    public function test_a_retried_delivery_is_processed_once(): void
    {
        $this->deliver($this->event('payment_intent.succeeded'))->assertJson(['outcome' => 'invoice_paid']);
        $this->deliver($this->event('payment_intent.succeeded'))->assertOk()->assertJson(['outcome' => 'duplicate']);

        $this->assertSame(1, WebhookEvent::count());
    }

    public function test_a_wrong_amount_does_not_mark_the_invoice_paid(): void
    {
        $this->deliver($this->event('payment_intent.succeeded', ['amount_received' => 100]))
            ->assertOk()
            ->assertJson(['outcome' => 'amount_mismatch']);

        $this->assertSame('open', $this->invoice->fresh()->status->value);
    }

    public function test_payment_failed_marks_the_subscription_past_due_and_success_restores_it(): void
    {
        $this->deliver($this->event('payment_intent.payment_failed', [], 'evt_fail'))->assertJson(['outcome' => 'payment_failed']);
        $this->assertSame('past_due', $this->invoice->subscription->fresh()->status->value);

        $this->deliver($this->event('payment_intent.succeeded', [], 'evt_ok'))->assertJson(['outcome' => 'invoice_paid']);
        $this->assertSame('active', $this->invoice->subscription->fresh()->status->value);
    }

    public function test_unrelated_events_are_acknowledged_and_ignored(): void
    {
        $this->deliver(['id' => 'evt_x', 'type' => 'customer.created', 'data' => ['object' => []]])
            ->assertOk()
            ->assertJson(['outcome' => 'ignored']);
    }
}
