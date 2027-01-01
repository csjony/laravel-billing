<?php

namespace App\Billing\Payments;

use App\Billing\BillingException;
use App\Billing\Stripe\StripeClient;
use App\Models\Customer;
use App\Models\Invoice;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;

/** Payments, saved cards and refunds on Stripe. Use a test-mode key (sk_test_...) outside production. */
final class StripeGateway implements PaymentGateway
{
    public function __construct(private readonly StripeClient $stripe) {}

    public function createPaymentIntent(Invoice $invoice): PaymentIntent
    {
        // Same key for the same invoice and amount, so a retried request never charges twice. A
        // canceled intent can't be paid any more, so the next one gets a key of its own.
        $after = $invoice->stripe_payment_intent_id ? "-after-{$invoice->stripe_payment_intent_id}" : '';

        return $this->intent($this->stripe->post('/payment_intents', array_filter([
            'amount' => $invoice->total_cents,
            'currency' => strtolower($invoice->currency),
            'customer' => $invoice->customer->stripe_customer_id,
            'description' => "Invoice {$invoice->number}",
            'automatic_payment_methods' => ['enabled' => 'true'],
            'metadata' => ['invoice_id' => (string) $invoice->id, 'invoice_number' => $invoice->number],
        ]), "invoice-{$invoice->id}-{$invoice->total_cents}{$after}"));
    }

    public function retrievePaymentIntent(string $id): PaymentIntent
    {
        return $this->intent($this->stripe->get("/payment_intents/$id"));
    }

    public function createSetupIntent(Customer $customer): PaymentIntent
    {
        if (! $customer->stripe_customer_id) {
            $created = $this->ok($this->stripe->post('/customers', [
                'name' => $customer->name, 'email' => $customer->email, 'metadata' => ['customer_id' => (string) $customer->id],
            ], "customer-{$customer->id}-".hash('crc32b', $customer->name.$customer->email)));
            $customer->update(['stripe_customer_id' => $created->json('id')]);
        }

        return $this->intent($this->stripe->post('/setup_intents', [
            'customer' => $customer->stripe_customer_id,
            'usage' => 'off_session',
            'payment_method_types' => ['card'],
        ], 'setup-'.bin2hex(random_bytes(12))));
    }

    public function savedCard(Customer $customer, string $setupIntentId): SavedCard
    {
        $intent = $this->ok($this->stripe->get("/setup_intents/$setupIntentId", ['expand' => ['payment_method']]));
        if (! $customer->stripe_customer_id || $intent->json('customer') !== $customer->stripe_customer_id) {
            throw new BillingException('This card was saved for another customer.');
        }
        if ($intent->json('status') !== 'succeeded') {
            throw new BillingException('The card has not been confirmed yet.');
        }

        return new SavedCard(
            paymentMethodId: $intent->json('payment_method.id'),
            brand: (string) $intent->json('payment_method.card.brand'),
            last4: (string) $intent->json('payment_method.card.last4'),
        );
    }

    public function refund(string $paymentRef, int $amountCents, string $idempotencyKey): string
    {
        $refund = $this->ok($this->stripe->post('/refunds', ['payment_intent' => $paymentRef, 'amount' => $amountCents], $idempotencyKey));
        if (in_array($refund->json('status'), ['failed', 'canceled'], true)) {
            throw new BillingException('The payment provider could not make the refund.');
        }

        return $refund->json('id');
    }

    private function intent(Response $response): PaymentIntent
    {
        $this->ok($response);

        return new PaymentIntent(id: $response->json('id'), clientSecret: $response->json('client_secret'), status: $response->json('status'));
    }

    private function ok(Response $response): Response
    {
        if ($response->failed()) {
            // Stripe's own message can name keys and account details, so it goes to the log only.
            Log::error('stripe.refused', ['status' => $response->status(), 'code' => $response->json('error.code'), 'type' => $response->json('error.type')]);
            throw new BillingException('The payment provider refused the request.');
        }

        return $response;
    }
}
