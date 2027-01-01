<?php

namespace App\Billing;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Payments\PaymentGateway;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\PaymentAttempt;
use App\Models\SubscriptionEvent as Event;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Refunds all or part of a paid invoice, recorded as a numbered credit note. When the invoice
 * was paid through a provider, the money goes back through it: the credit note is recorded as
 * pending first, and its id is the provider's idempotency key, so a lost answer or a crash is
 * finished by finishPending() without refunding twice.
 */
final class RefundService
{
    public const REASONS = ['requested_by_customer', 'duplicate', 'service_issue', 'goodwill'];

    public function __construct(
        private readonly SubscriptionService $subscriptions,
        private readonly PaymentGateway $gateway,
    ) {}

    public function refund(Invoice $invoice, int $amountCents, string $reason, CarbonImmutable $now, ?string $memo = null): CreditNote
    {
        if (! in_array($reason, self::REASONS, true)) {
            throw new BillingException('Unknown refund reason.');
        }

        $note = DB::transaction(function () use ($invoice, $amountCents, $reason, $now, $memo) {
            $locked = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== InvoiceStatus::Paid) {
                throw new BillingException('Only paid invoices can be refunded.');
            }
            $left = $locked->total_cents - $locked->amount_refunded_cents;
            if ($amountCents < 1 || $amountCents > $left) {
                throw new BillingException(sprintf('The refund must be between 0.01 and %.2f.', $left / 100));
            }

            $locked->increment('amount_refunded_cents', $amountCents);
            $note = $locked->creditNotes()->create([
                'amount_cents' => $amountCents, 'reason' => $reason, 'memo' => (string) $memo,
                'status' => $this->paymentRef($locked) ? CreditNote::PENDING : CreditNote::SUCCEEDED,
            ]);
            $note->forceFill(['number' => sprintf('CN-%s-%05d', $now->format('Y'), $note->id), 'created_at' => $now, 'updated_at' => $now])->save();
            if ($note->status === CreditNote::SUCCEEDED) {
                $this->record($locked, $note, $now);
            }

            return $note;
        });

        if ($note->status === CreditNote::PENDING) {
            try {
                $this->send($note, $now);
            } catch (ProviderUnavailable) {
                Log::warning('billing.refund_pending', ['credit_note' => $note->number]);
            }
        }

        return $note->refresh();
    }

    /** Sends refunds that never got an answer again, with the same key. Returns how many were settled. */
    public function finishPending(CarbonImmutable $now): int
    {
        $done = 0;
        $notes = CreditNote::where('status', CreditNote::PENDING)->where('created_at', '<=', $now->subMinutes(10))->orderBy('id')->get();
        foreach ($notes as $note) {
            if ($note->created_at->lessThan($now->subHours(23))) {
                Log::critical('billing.refund_outcome_unknown', ['credit_note' => $note->number]);

                continue; // the provider has forgotten the key; a person has to look
            }
            try {
                $this->send($note, $now);
                $done++;
            } catch (ProviderUnavailable) {
                continue;
            } catch (BillingException) {
                $done++; // refused, and the credit note says so
            }
        }

        return $done;
    }

    private function send(CreditNote $note, CarbonImmutable $now): void
    {
        try {
            $ref = $this->gateway->refund($this->paymentRef($note->invoice), $note->amount_cents, "credit-note-{$note->id}");
        } catch (BillingException $e) {
            DB::transaction(function () use ($note) {
                $invoice = Invoice::whereKey($note->invoice_id)->lockForUpdate()->firstOrFail();
                if ($note->refresh()->status === CreditNote::PENDING) {
                    $note->update(['status' => CreditNote::FAILED]);
                    $invoice->decrement('amount_refunded_cents', $note->amount_cents);
                }
            });
            throw $e;
        }
        DB::transaction(function () use ($note, $ref, $now) {
            $invoice = Invoice::whereKey($note->invoice_id)->lockForUpdate()->firstOrFail();
            if ($note->refresh()->status === CreditNote::PENDING) {
                $note->update(['status' => CreditNote::SUCCEEDED, 'provider_ref' => $ref]);
                $this->record($invoice, $note, $now);
            }
        });
    }

    /** The provider's id for the payment that settled the invoice; null when no provider was involved. */
    private function paymentRef(Invoice $invoice): ?string
    {
        return $invoice->attempts()->where('status', PaymentAttempt::SUCCEEDED)->whereNotNull('provider_ref')->oldest('id')->value('provider_ref');
    }

    private function record(Invoice $invoice, CreditNote $note, CarbonImmutable $now): void
    {
        if ($invoice->subscription) {
            $this->subscriptions->recordEvent($invoice->subscription, Event::REFUNDED, $now, ['invoice' => $invoice->number, 'amount_cents' => $note->amount_cents, 'reason' => $note->reason]);
        }
    }
}
