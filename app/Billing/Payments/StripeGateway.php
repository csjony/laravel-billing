<?php

namespace App\Billing\Payments;

use App\Billing\BillingException;
use App\Models\Invoice;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/** Stripe PaymentIntents over plain HTTPS. Use a test-mode key (sk_test_...) outside production. */
final class StripeGateway implements PaymentGateway
{
    public function createPaymentIntent(Invoice $invoice): PaymentIntent
    {
        $secret = config('billing.stripe.secret');
        if (! $secret) {
            throw new BillingException('Payments are not configured.');
        }

        try {
            $response = Http::baseUrl(config('billing.stripe.api_base'))
                ->withToken($secret)
                // Same key for the same invoice and amount, so a retried request never charges twice.
                ->withHeaders(['Idempotency-Key' => "invoice-{$invoice->id}-{$invoice->total_cents}"])
                ->asForm()
                ->timeout(10)
                ->retry(2, 200, fn ($e) => $e instanceof ConnectionException)
                ->post('/payment_intents', [
                    'amount' => $invoice->total_cents,
                    'currency' => strtolower($invoice->currency),
                    'description' => "Invoice {$invoice->number}",
                    'automatic_payment_methods' => ['enabled' => 'true'],
                    'metadata' => ['invoice_id' => (string) $invoice->id, 'invoice_number' => $invoice->number],
                ])
                ->throw();
        } catch (RequestException|ConnectionException $e) {
            Log::warning('stripe.payment_intent_failed', [
                'invoice_id' => $invoice->id,
                'status' => $e instanceof RequestException ? $e->response->status() : null,
            ]);
            throw new BillingException('The payment provider is unavailable. Please try again.');
        }

        return new PaymentIntent(
            id: $response->json('id'),
            clientSecret: $response->json('client_secret'),
            status: $response->json('status'),
        );
    }
}
