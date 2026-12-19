<?php

namespace App\Billing\Webhooks;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\SubscriptionStatus;
use App\Models\Invoice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/** Applies a verified Stripe event. Runs inside the webhook's transaction. Returns what happened. */
final class StripeEventHandler
{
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
        $invoice = $this->invoiceFor($intent);
        if (! $invoice) {
            return 'unknown_invoice';
        }
        if ($invoice->status === InvoiceStatus::Paid) {
            return 'already_paid';
        }
        if ($invoice->status === InvoiceStatus::Void) {
            Log::warning('stripe.paid_void_invoice', ['invoice_id' => $invoice->id]);

            return 'invoice_void'; // needs a refund by a person
        }

        $received = (int) ($intent['amount_received'] ?? 0);
        $currency = strtoupper((string) ($intent['currency'] ?? ''));
        if ($received !== $invoice->total_cents || $currency !== $invoice->currency) {
            Log::warning('stripe.amount_mismatch', [
                'invoice_id' => $invoice->id,
                'expected' => $invoice->total_cents,
                'received' => $received,
            ]);

            return 'amount_mismatch';
        }

        $invoice->update(['status' => InvoiceStatus::Paid, 'paid_at' => CarbonImmutable::createFromTimestamp($created)]);

        $subscription = $invoice->subscription;
        $stillOverdue = $subscription?->invoices()
            ->where('status', InvoiceStatus::Open)
            ->where('due_at', '<', now())
            ->exists();
        if ($subscription?->status === SubscriptionStatus::PastDue && ! $stillOverdue) {
            $subscription->update(['status' => SubscriptionStatus::Active]);
        }

        return 'invoice_paid';
    }

    private function failed(array $intent): string
    {
        $invoice = $this->invoiceFor($intent);
        if (! $invoice || $invoice->status !== InvoiceStatus::Open) {
            return 'ignored';
        }

        $subscription = $invoice->subscription;
        if ($subscription?->status === SubscriptionStatus::Active) {
            $subscription->update(['status' => SubscriptionStatus::PastDue]);
        }

        return 'payment_failed';
    }

    private function invoiceFor(array $intent): ?Invoice
    {
        $id = $intent['id'] ?? null;

        return $id ? Invoice::where('stripe_payment_intent_id', $id)->lockForUpdate()->first() : null;
    }
}
