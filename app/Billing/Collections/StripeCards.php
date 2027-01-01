<?php

namespace App\Billing\Collections;

use App\Billing\Stripe\StripeClient;
use App\Models\Invoice;
use App\Models\PaymentAttempt;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;

/** Charges the customer's saved card through Stripe while they're away ("off session"). */
final class StripeCards implements PaymentCollector
{
    public function __construct(private readonly StripeClient $stripe) {}

    public function charge(Invoice $invoice, PaymentAttempt $attempt): ChargeResult
    {
        if ($attempt->provider_ref) {
            return $this->read($this->stripe->get("/payment_intents/{$attempt->provider_ref}"));
        }

        $customer = $invoice->customer;
        if (! $customer->stripe_customer_id || ! $customer->stripe_payment_method_id) {
            return ChargeResult::failed('no_card');
        }
        // The customer may have the payment page open. Close that payment first, so the invoice
        // can't be paid twice; if it can't be closed, it's being paid there.
        if ($invoice->stripe_payment_intent_id && ! $this->close($invoice->stripe_payment_intent_id)) {
            return ChargeResult::notSent('being_paid_by_customer');
        }

        return $this->read($this->stripe->post('/payment_intents', [
            'amount' => $attempt->amount_cents,
            'currency' => strtolower($invoice->currency),
            'customer' => $customer->stripe_customer_id,
            'payment_method' => $customer->stripe_payment_method_id,
            'off_session' => 'true',
            'confirm' => 'true',
            'description' => "Invoice {$invoice->number}",
            'metadata' => ['invoice_id' => (string) $invoice->id, 'attempt_id' => (string) $attempt->id],
        ], $attempt->idempotency_key));
    }

    private function read(Response $response): ChargeResult
    {
        if ($response->status() === 402 || $response->json('error.type') === 'card_error') {
            $error = $response->json('error');

            return ChargeResult::failed($error['decline_code'] ?? $error['code'] ?? 'card_declined', $error['payment_intent']['id'] ?? null);
        }
        if ($response->failed()) {
            Log::error('stripe.charge_refused', ['status' => $response->status(), 'code' => $response->json('error.code')]);

            return ChargeResult::notSent('provider_refused');
        }

        $ref = $response->json('id');

        return match ($response->json('status')) {
            'succeeded' => ChargeResult::succeeded($ref),
            'processing' => ChargeResult::pending($ref),
            // The bank wants the customer present (3-D Secure): they pay on the payment page.
            'requires_action' => ChargeResult::failed('authentication_required', $ref),
            default => ChargeResult::failed($response->json('last_payment_error.decline_code') ?? $response->json('last_payment_error.code') ?? 'card_declined', $ref),
        };
    }

    private function close(string $intentId): bool
    {
        if ($this->stripe->get("/payment_intents/$intentId")->json('status') === 'canceled') {
            return true;
        }

        return $this->stripe->post("/payment_intents/$intentId/cancel", [], "cancel-$intentId")->json('status') === 'canceled';
    }
}
