<?php

namespace App\Billing\Collections;

use App\Billing\BillingException;
use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\ProviderUnavailable;
use App\Billing\SubscriptionService;
use App\Models\Invoice;
use App\Models\PaymentAttempt;
use App\Models\Subscription;
use App\Models\SubscriptionEvent as Event;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Collects invoices from the card on file and retries failed payments on a schedule
 * (config billing.retry_days). After the last failed retry the invoice is written off as
 * uncollectible and the subscription is canceled, which is counted as involuntary churn.
 *
 * A card charge can't be rolled back, so it never happens inside a database transaction:
 *
 *   1. begin()   records the attempt, with its idempotency key, and commits
 *   2. charge    asks the provider, holding no locks
 *   3. settle()  records the answer
 *
 * If the process dies or the provider goes quiet between 1 and 3, the attempt is still on
 * record as "processing". recover() sends it again with the same key and gets the answer to
 * the first charge, not a second charge.
 */
final class DunningService
{
    /** An attempt with no answer after this many minutes is looked up again. */
    public const RECOVER_AFTER_MINUTES = 10;

    /** Providers forget idempotency keys after a day, so an older attempt needs a person. */
    public const KEY_LIFETIME_HOURS = 23;

    /** Invoices the last run couldn't process; each is in the error log. */
    public int $errors = 0;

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

    /** Charges one new invoice at once, the way a card on file is charged at checkout. */
    public function collect(Invoice $invoice, CarbonImmutable $now): void
    {
        try {
            $this->try($invoice->id, $now, null);
        } catch (ProviderUnavailable) {
            // The attempt is on record; recover() settles it.
        }
    }

    /** Tries one invoice now, e.g. after the customer updated their card. */
    public function attempt(Invoice $invoice, CarbonImmutable $now): Invoice
    {
        $this->try($invoice->id, $now, 'manual');

        return $invoice->fresh(['attempts']);
    }

    /** Finds out what happened to charges that never got an answer. Returns how many were settled. */
    public function recover(CarbonImmutable $now): int
    {
        $settled = 0;
        $stuck = PaymentAttempt::where('status', PaymentAttempt::PROCESSING)
            ->where('attempted_at', '<=', $now->subMinutes(self::RECOVER_AFTER_MINUTES))->orderBy('id')->get();
        foreach ($stuck as $attempt) {
            $invoice = $attempt->invoice()->with('customer')->first();
            $tooOld = $attempt->attempted_at->lessThan($now->subHours(self::KEY_LIFETIME_HOURS));
            if (! $attempt->provider_ref && ($tooOld || $invoice->status !== InvoiceStatus::Open)) {
                // Sending it now could be a second charge.
                $attempt->update(['status' => PaymentAttempt::UNKNOWN]);
                Log::critical('billing.charge_outcome_unknown', ['invoice_id' => $invoice->id, 'attempt_id' => $attempt->id]);

                continue;
            }
            try {
                $settled += $this->settle($attempt, $this->collector->charge($invoice, $attempt), $now) ? 1 : 0;
            } catch (Throwable $e) {
                $this->failed($e, $invoice->id);
            }
        }

        return $settled;
    }

    private function run($query, CarbonImmutable $now): int
    {
        $count = 0;
        foreach ($query->orderBy('id')->pluck('id') as $id) {
            // One bad invoice, or one request the provider drops, doesn't hold back the rest.
            try {
                $count += $this->try($id, $now, null) ? 1 : 0;
            } catch (Throwable $e) {
                $this->failed($e, $id);
            }
        }

        return $count;
    }

    private function try(int $invoiceId, CarbonImmutable $now, ?string $source): bool
    {
        $attempt = $this->begin($invoiceId, $now, $source);
        if (! $attempt) {
            return false; // paid, voided or being charged by another worker
        }
        $this->settle($attempt, $this->collector->charge($attempt->invoice()->with('customer')->first(), $attempt), $now);

        return true;
    }

    private function begin(int $invoiceId, CarbonImmutable $now, ?string $source): ?PaymentAttempt
    {
        return DB::transaction(function () use ($invoiceId, $now, $source) {
            [$invoice] = $this->lock($invoiceId);
            // An attempt whose outcome was lost blocks new ones too: it may have taken the money.
            $inFlight = $invoice?->attempts()->whereIn('status', [PaymentAttempt::PROCESSING, PaymentAttempt::UNKNOWN])->exists();
            if ($source === 'manual') {
                if ($invoice?->status !== InvoiceStatus::Open) {
                    throw new BillingException('Only open invoices can be charged.');
                }
                if ($inFlight) {
                    throw new BillingException('An earlier charge for this invoice has no answer yet.');
                }
            } else {
                // Another worker may have tried it since this run made its list.
                $due = $invoice && ($invoice->next_attempt_at ? $invoice->next_attempt_at->lessThanOrEqualTo($now) : $invoice->attempt_count === 0);
                if (! $due || $inFlight || $invoice->status !== InvoiceStatus::Open) {
                    return null;
                }
                $source = $invoice->attempt_count === 0 ? 'automatic' : 'retry';
            }

            return $invoice->attempts()->create([
                'amount_cents' => $invoice->total_cents, 'status' => PaymentAttempt::PROCESSING, 'source' => $source,
                'idempotency_key' => "attempt-{$invoice->id}-".Str::uuid(), 'attempted_at' => $now,
            ]);
        }, 3);
    }

    /** Records the answer to an attempt. Safe to call twice: a webhook may bring the same answer first. */
    public function settle(PaymentAttempt $attempt, ChargeResult $result, CarbonImmutable $now): bool
    {
        return DB::transaction(function () use ($attempt, $result, $now) {
            [$invoice, $sub] = $this->lock($attempt->invoice_id);
            $attempt->refresh();
            if ($attempt->status !== PaymentAttempt::PROCESSING && $attempt->status !== PaymentAttempt::UNKNOWN) {
                return false;
            }
            $attempt->update([
                'status' => $result->status, 'failure_code' => $result->failureCode, 'provider_ref' => $result->ref ?? $attempt->provider_ref,
            ]);

            return match ($result->status) {
                'succeeded' => $this->paid($invoice, $sub, $now),
                'failed' => $this->declined($invoice, $sub, $attempt, $now),
                default => false,
            };
        }, 3);
    }

    private function paid(Invoice $invoice, ?Subscription $sub, CarbonImmutable $now): bool
    {
        $failedBefore = $invoice->attempt_count;
        $invoice->attempt_count++;
        if ($invoice->status === InvoiceStatus::Paid || $invoice->status === InvoiceStatus::Void) {
            // Real money for an invoice that didn't need it. Someone has to send it back.
            $invoice->save();
            Log::critical('billing.charged_without_need', ['invoice_id' => $invoice->id, 'status' => $invoice->status->value]);

            return true;
        }

        $this->markPaid($invoice, $sub, $now, $now);
        if ($sub && $failedBefore > 0) {
            $this->subscriptions->recordEvent($sub, Event::PAYMENT_RECOVERED, $now, ['invoice' => $invoice->number, 'attempts' => $invoice->attempt_count]);
        }

        return true;
    }

    /** Settles an invoice and brings its subscription back once nothing else is owed. Call with both rows locked. */
    public function markPaid(Invoice $invoice, ?Subscription $sub, CarbonImmutable $paidAt, CarbonImmutable $now): void
    {
        $invoice->fill(['status' => InvoiceStatus::Paid, 'paid_at' => $paidAt, 'next_attempt_at' => null])->save();
        if ($sub?->status === SubscriptionStatus::PastDue && ! $this->stillOwes($sub, $now)) {
            $sub->update(['status' => SubscriptionStatus::Active]);
        }
    }

    private function declined(Invoice $invoice, ?Subscription $sub, PaymentAttempt $attempt, CarbonImmutable $now): bool
    {
        $failedBefore = $invoice->attempt_count;
        $invoice->attempt_count++;
        if ($invoice->status !== InvoiceStatus::Open) {
            return $invoice->save(); // settled another way while the card was being tried
        }
        if ($sub?->status === SubscriptionStatus::Canceled) {
            // Canceled while the card was being tried: nothing more to collect.
            return $invoice->fill(['status' => InvoiceStatus::Void, 'next_attempt_at' => null])->save();
        }

        // Only scheduled tries use up the schedule. Someone pressing "charge now" on a bad card
        // must not bring the cancellation forward.
        $schedule = (array) config('billing.retry_days');
        $tries = $invoice->attempts()->whereIn('source', ['automatic', 'retry'])->where('status', PaymentAttempt::FAILED)->count();
        $planned = $attempt->source === 'manual' && $invoice->next_attempt_at !== null;
        if (! $planned) {
            $retriesUsed = max(0, $tries - 1);
            if ($retriesUsed >= count($schedule)) {
                return $this->writeOff($invoice, $sub, $now);
            }
            $invoice->next_attempt_at = $now->addDays((int) $schedule[$retriesUsed]);
        }
        $invoice->save();
        if ($sub?->status === SubscriptionStatus::Active) {
            $sub->update(['status' => SubscriptionStatus::PastDue]);
        }
        if ($sub && $failedBefore === 0) {
            $this->subscriptions->recordEvent($sub, Event::PAYMENT_FAILED, $now, ['invoice' => $invoice->number, 'code' => $attempt->failure_code]);
        }

        return true;
    }

    /** Out of retries: gives up on the invoice and ends the subscription. */
    private function writeOff(Invoice $invoice, ?Subscription $sub, CarbonImmutable $now): bool
    {
        $invoice->fill(['status' => InvoiceStatus::Uncollectible, 'next_attempt_at' => null])->save();
        if ($sub) {
            $this->subscriptions->cancel($sub, false, $now, 'payment_failed');
        }

        return true;
    }

    /**
     * Locks an invoice and its subscription, always the subscription first. Every writer takes
     * them in this order, so two of them can't each hold what the other needs.
     *
     * @return array{0: ?Invoice, 1: ?Subscription}
     */
    public function lock(int $invoiceId): array
    {
        $subId = Invoice::whereKey($invoiceId)->value('subscription_id');
        $sub = $subId ? Subscription::with('plan', 'coupon')->whereKey($subId)->lockForUpdate()->first() : null;

        return [Invoice::whereKey($invoiceId)->lockForUpdate()->first(), $sub];
    }

    private function stillOwes(Subscription $sub, CarbonImmutable $now): bool
    {
        return $sub->invoices()->where('status', InvoiceStatus::Open)->where(fn ($q) => $q->where('attempt_count', '>', 0)->orWhere('due_at', '<', $now))->exists();
    }

    private function failed(Throwable $e, int $invoiceId): void
    {
        $this->errors++;
        Log::error('billing.charge_error', ['invoice_id' => $invoiceId, 'error' => $e->getMessage()]);
        if (! $e instanceof ProviderUnavailable) {
            report($e);
        }
    }
}
