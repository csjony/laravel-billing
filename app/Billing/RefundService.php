<?php

namespace App\Billing;

use App\Billing\Enums\InvoiceStatus;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\SubscriptionEvent as Event;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Refunds all or part of a paid invoice, recorded as a numbered credit note. */
final class RefundService
{
    public const REASONS = ['requested_by_customer', 'duplicate', 'service_issue', 'goodwill'];

    public function __construct(private readonly SubscriptionService $subscriptions) {}

    public function refund(Invoice $invoice, int $amountCents, string $reason, CarbonImmutable $now, ?string $memo = null): CreditNote
    {
        if (! in_array($reason, self::REASONS, true)) {
            throw new BillingException('Unknown refund reason.');
        }

        return DB::transaction(function () use ($invoice, $amountCents, $reason, $now, $memo) {
            $locked = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== InvoiceStatus::Paid) {
                throw new BillingException('Only paid invoices can be refunded.');
            }
            $left = $locked->total_cents - $locked->amount_refunded_cents;
            if ($amountCents < 1 || $amountCents > $left) {
                throw new BillingException(sprintf('The refund must be between 0.01 and %.2f.', $left / 100));
            }

            $locked->increment('amount_refunded_cents', $amountCents);
            $note = $locked->creditNotes()->create(['amount_cents' => $amountCents, 'reason' => $reason, 'memo' => (string) $memo]);
            $note->forceFill(['number' => sprintf('CN-%s-%05d', $now->format('Y'), $note->id), 'created_at' => $now, 'updated_at' => $now])->save();

            if ($locked->subscription) {
                $this->subscriptions->recordEvent($locked->subscription, Event::REFUNDED, $now, ['invoice' => $locked->number, 'amount_cents' => $amountCents, 'reason' => $reason]);
            }

            return $note;
        });
    }
}
