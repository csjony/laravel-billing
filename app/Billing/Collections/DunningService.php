<?php

namespace App\Billing\Collections;

use App\Billing\BillingException;
use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\SubscriptionService;
use App\Models\Invoice;
use App\Models\Subscription;
use App\Models\SubscriptionEvent as Event;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Collects invoices from the card on file and retries failed payments on a schedule
 * (config billing.retry_days). After the last failed retry the invoice is written off as
 * uncollectible and the subscription is canceled, which is counted as involuntary churn.
 */
final class DunningService
{
    public function __construct(
        private readonly PaymentCollector $collector,
        private readonly SubscriptionService $subscriptions,
    ) {}

    /** Charges every open invoice that hasn't been tried yet. */
    public function collectNew(CarbonImmutable $now): int
    {
        return $this->run(Invoice::query()->where('status', InvoiceStatus::Open)->where('attempt_count', 0)->whereNull('next_attempt_at'), $now);
    }

    /** Retries every invoice whose next attempt is due. */
    public function retryDue(CarbonImmutable $now): int
    {
        return $this->run(Invoice::query()->where('status', InvoiceStatus::Open)->where('next_attempt_at', '<=', $now), $now);
    }

    /** Tries one invoice now, e.g. after the customer updated their card. */
    public function attempt(Invoice $invoice, CarbonImmutable $now, string $source = 'manual'): Invoice
    {
        return DB::transaction(function () use ($invoice, $now, $source) {
            $locked = Invoice::with('customer', 'subscription.plan')->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== InvoiceStatus::Open) {
                throw new BillingException('Only open invoices can be charged.');
            }
            $this->charge($locked, $now, $source);

            return $locked->fresh(['attempts']);
        });
    }

    private function run($query, CarbonImmutable $now): int
    {
        $count = 0;
        foreach ($query->orderBy('id')->pluck('id') as $id) {
            $count += DB::transaction(function () use ($id, $now) {
                $invoice = Invoice::with('customer', 'subscription.plan')->whereKey($id)->lockForUpdate()->first();
                if (! $invoice || $invoice->status !== InvoiceStatus::Open) {
                    return 0; // paid or voided in the meantime
                }
                $this->charge($invoice, $now, $invoice->attempt_count === 0 ? 'automatic' : 'retry');

                return 1;
            });
        }

        return $count;
    }

    private function charge(Invoice $invoice, CarbonImmutable $now, string $source): void
    {
        $result = $this->collector->charge($invoice);
        $invoice->attempts()->create([
            'amount_cents' => $invoice->total_cents, 'status' => $result->ok ? 'succeeded' : 'failed',
            'failure_code' => $result->failureCode, 'source' => $source, 'attempted_at' => $now,
        ]);
        $failedBefore = $invoice->attempt_count;
        $invoice->attempt_count++;
        $sub = $invoice->subscription;

        if ($result->ok) {
            $invoice->fill(['status' => InvoiceStatus::Paid, 'paid_at' => $now, 'next_attempt_at' => null])->save();
            if ($sub && $sub->status === SubscriptionStatus::PastDue && ! $this->stillOwes($sub)) {
                $sub->update(['status' => SubscriptionStatus::Active]);
            }
            if ($sub && $failedBefore > 0) {
                $this->subscriptions->recordEvent($sub, Event::PAYMENT_RECOVERED, $now, ['invoice' => $invoice->number, 'attempts' => $invoice->attempt_count]);
            }

            return;
        }

        $schedule = (array) config('billing.retry_days');
        $retriesUsed = $invoice->attempt_count - 1;
        if ($retriesUsed < count($schedule)) {
            $invoice->next_attempt_at = $now->addDays((int) $schedule[$retriesUsed]);
            $invoice->save();
            if ($sub && $sub->status === SubscriptionStatus::Active) {
                $sub->update(['status' => SubscriptionStatus::PastDue]);
            }
            if ($sub && $failedBefore === 0) {
                $this->subscriptions->recordEvent($sub, Event::PAYMENT_FAILED, $now, ['invoice' => $invoice->number, 'code' => $result->failureCode]);
            }

            return;
        }

        // Out of retries: write the invoice off and end the subscription.
        $invoice->fill(['status' => InvoiceStatus::Uncollectible, 'next_attempt_at' => null])->save();
        if ($sub && $sub->status !== SubscriptionStatus::Canceled) {
            $this->subscriptions->cancel($sub, false, $now, 'payment_failed');
        }
    }

    private function stillOwes(Subscription $sub): bool
    {
        return $sub->invoices()->where('status', InvoiceStatus::Open)->where(fn ($q) => $q->where('attempt_count', '>', 0)->orWhere('due_at', '<', now()))->exists();
    }
}
