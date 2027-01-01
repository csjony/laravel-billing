<?php

namespace Tests\Feature;

use App\Models\Invoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class StripePaymentTest extends TestCase
{
    use RefreshDatabase;

    private function openInvoice(): Invoice
    {
        $this->plan('starter', 900);
        $customer = $this->customer();
        $this->postJson("/api/customers/{$customer->id}/subscriptions", ['plan' => 'starter'], $this->auth());

        return Invoice::sole();
    }

    public function test_pay_creates_a_payment_intent_with_an_idempotency_key(): void
    {
        Http::fake([
            'api.stripe.com/v1/payment_intents' => Http::response([
                'id' => 'pi_123',
                'client_secret' => 'pi_123_secret_abc',
                'status' => 'requires_payment_method',
            ]),
        ]);
        $invoice = $this->openInvoice();

        $this->postJson("/api/invoices/{$invoice->id}/pay", [], $this->auth())
            ->assertOk()
            ->assertJson(['payment_intent_id' => 'pi_123', 'client_secret' => 'pi_123_secret_abc']);

        $this->assertSame('pi_123', $invoice->fresh()->stripe_payment_intent_id);
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer sk_test_fake')
            && $request->hasHeader('Idempotency-Key', "invoice-{$invoice->id}-1080")
            && $request['amount'] === 1080
            && $request['currency'] === 'usd'
            && $request['metadata']['invoice_id'] === (string) $invoice->id);
    }

    public function test_provider_errors_become_a_clear_message(): void
    {
        Http::fake(['api.stripe.com/*' => Http::response(['error' => ['message' => 'boom']], 500)]);
        $invoice = $this->openInvoice();

        $this->postJson("/api/invoices/{$invoice->id}/pay", [], $this->auth())
            ->assertServiceUnavailable()
            ->assertJsonPath('message', 'The payment provider is unavailable. Please try again.');
        $this->assertNull($invoice->fresh()->stripe_payment_intent_id);
    }

    public function test_only_open_invoices_can_be_paid(): void
    {
        Http::fake();
        $invoice = $this->openInvoice();
        $invoice->update(['status' => 'paid', 'paid_at' => now()]);

        $this->postJson("/api/invoices/{$invoice->id}/pay", [], $this->auth())->assertUnprocessable();
        Http::assertNothingSent();
    }
}
