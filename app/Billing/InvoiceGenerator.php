<?php

namespace App\Billing;

use App\Billing\Enums\InvoiceStatus;
use App\Models\Invoice;
use App\Models\Subscription;
use Carbon\CarbonImmutable;

final class InvoiceGenerator
{
    /**
     * Creates an invoice for a subscription. Call inside a transaction.
     *
     * @param  array<int, array{description: string, amount_cents: int}>  $lines
     */
    public function create(
        Subscription $subscription,
        string $reason,
        CarbonImmutable $periodStart,
        CarbonImmutable $periodEnd,
        array $lines,
        CarbonImmutable $now,
    ): Invoice {
        $discount = -array_sum(array_map(fn ($l) => ($l['discount'] ?? false) ? $l['amount_cents'] : 0, $lines));
        $lines = array_map(fn ($l) => ['description' => $l['description'], 'amount_cents' => $l['amount_cents']], $lines);
        $subtotal = array_sum(array_column($lines, 'amount_cents'));
        if ($subtotal < 0) {
            throw new BillingException('An invoice total cannot be negative.');
        }
        $tax = self::tax($subtotal, (int) config('billing.tax_rate_bps'));
        $total = $subtotal + $tax;

        $invoice = Invoice::create([
            'customer_id' => $subscription->customer_id,
            'subscription_id' => $subscription->id,
            'reason' => $reason,
            // Nothing to collect on a free invoice, so it's settled straight away.
            'status' => $total === 0 ? InvoiceStatus::Paid : InvoiceStatus::Open,
            'currency' => $subscription->plan->currency,
            'subtotal_cents' => $subtotal,
            'discount_cents' => $discount,
            'tax_cents' => $tax,
            'total_cents' => $total,
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'due_at' => $now->addDays((int) config('billing.payment_terms_days')),
            'paid_at' => $total === 0 ? $now : null,
        ]);
        $invoice->lines()->createMany($lines);

        // Sequential, human-readable numbers taken from the primary key, so they never collide.
        $invoice->update(['number' => sprintf('INV-%s-%06d', $now->format('Y'), $invoice->id)]);

        return $invoice;
    }

    /** Tax in cents, rounded half up. */
    public static function tax(int $subtotalCents, int $rateBps): int
    {
        return intdiv($subtotalCents * $rateBps + 5_000, 10_000);
    }
}
