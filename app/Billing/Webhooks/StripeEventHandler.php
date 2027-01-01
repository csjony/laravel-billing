<?php

namespace App\Billing\Webhooks;

use App\Billing\Collections\ChargeResult;
use App\Billing\Collections\DunningService;
use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\SubscriptionStatus;
use App\Models\Invoice;
use App\Models\PaymentAttempt;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/** Applies a verified Stripe event. Runs inside the webhook's transaction. Returns what happened. */
final class StripeEventHandler
{
    public function __construct(private readonly DunningService $dunning) {}

    public function handle(array $event): string
    {
        $object = $event['data']['object'] ?? [];

        return match ($event['type'] ?? null) {
            'payment_intent.succeeded' => $this->succeeded($object, (int) ($event['created'] ?? time())),
            'payment_intent.payment_failed' => $this->failed($object),
            default => 'ignored',
        };
    }

    private function succeeded(array $intent, int $created): string
    {
        [$attempt, $invoiceId] = $this->find($intent);
        if (! $invoiceId) {
            return 'unknown_invoice';
        }
        [$invoice, $sub] = $this->dunning->lock($invoiceId);

        $received = (int) ($intent['amount_received'] ?? 0);
        $currency = strtoupper((string) ($intent['currency'] ?? ''));
        if ($received !== $invoice->total_cents || $currency !== $invoice->currency) {
            Log::critical('stripe.amount_mismatch', ['invoice_id' => $invoice->id, 'expected' => $invoice->total_cents, 'received' => $received]);

            return 'amount_mismatch';
        }

        $paidAt = CarbonImmutable::createFromTimestamp($created);
        // The answer to a card charge of ours, perhaps before the charge's own request returned.
        if ($attempt) {
            return $this->dunning->settle($attempt, ChargeResult::succeeded($intent['id']), $paidAt) ? 'invoice_paid' : 'already_paid';
        }

        // Paid by the customer on the payment page. The payment goes on record whatever the
        // invoice says now, because the money is real.
        $invoice->attempts()->create([
            'amount_cents' => $received, 'status' => PaymentAttempt::SUCCEEDED, 'source' => 'webhook', 'provider_ref' => $intent['id'], 'attempted_at' => $paidAt,
        ]);
        if ($invoice->status === InvoiceStatus::Paid || $invoice->status === InvoiceStatus::Void) {
            Log::critical('billing.charged_without_need', ['invoice_id' => $invoice->id, 'status' => $invoice->status->value]);

            return $invoice->status === InvoiceStatus::Paid ? 'paid_twice' : 'invoice_void'; // needs a refund by a person
        }
        $this->dunning->markPaid($invoice, $sub, $paidAt, CarbonImmutable::now());

        return 'invoice_paid';
    }

    private function failed(array $intent): string
    {
        [$attempt, $invoiceId] = $this->find($intent);
        if (! $invoiceId) {
            return 'ignored';
        }
        if ($attempt) {
            $error = $intent['last_payment_error'] ?? [];
            $result = ChargeResult::failed($error['decline_code'] ?? $error['code'] ?? 'card_declined', $intent['id']);

            return $this->dunning->settle($attempt, $result, CarbonImmutable::now()) ? 'payment_failed' : 'ignored';
        }

        [$invoice, $sub] = $this->dunning->lock($invoiceId);
        if ($invoice->status !== InvoiceStatus::Open) {
            return 'ignored';
        }
        if ($sub?->status === SubscriptionStatus::Active) {
            $sub->update(['status' => SubscriptionStatus::PastDue]);
        }

        return 'payment_failed';
    }

    /**
     * Which of our charges or invoices a payment belongs to. Our ids travel in the payment's
     * metadata; the event is signed, so they can be trusted.
     *
     * @return array{0: ?PaymentAttempt, 1: ?int}
     */
    private function find(array $intent): array
    {
        $id = $intent['id'] ?? null;
        if (! $id) {
            return [null, null];
        }
        $attempt = PaymentAttempt::where('provider_ref', $id)->first();
        if (! $attempt && isset($intent['metadata']['attempt_id'])) {
            $attempt = PaymentAttempt::whereKey((int) $intent['metadata']['attempt_id'])->where('invoice_id', (int) ($intent['metadata']['invoice_id'] ?? 0))->first();
        }
        if ($attempt) {
            return [$attempt, $attempt->invoice_id];
        }
        $invoice = Invoice::where('stripe_payment_intent_id', $id)->first() ?? Invoice::find((int) ($intent['metadata']['invoice_id'] ?? 0));

        return [null, $invoice?->id];
    }
}
