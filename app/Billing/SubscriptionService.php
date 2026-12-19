<?php

namespace App\Billing;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\SubscriptionStatus;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Plan;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class SubscriptionService
{
    public function __construct(private readonly InvoiceGenerator $invoices) {}

    /** Starts a subscription and invoices the first period. */
    public function subscribe(Customer $customer, Plan $plan, CarbonImmutable $now): Subscription
    {
        if (! $plan->active) {
            throw new BillingException('This plan is no longer available.');
        }

        return DB::transaction(function () use ($customer, $plan, $now) {
            // Lock the customer so two requests can't both start a subscription.
            Customer::whereKey($customer->id)->lockForUpdate()->first();
            $hasLive = $customer->subscriptions()->where('status', '!=', SubscriptionStatus::Canceled)->exists();
            if ($hasLive) {
                throw new BillingException('This customer already has a subscription. Change its plan instead.');
            }

            $end = BillingPeriod::nextBoundary($now, $plan->interval, $now);
            $subscription = $customer->subscriptions()->create([
                'plan_id' => $plan->id,
                'status' => SubscriptionStatus::Active,
                'billing_anchor' => $now,
                'current_period_start' => $now,
                'current_period_end' => $end,
            ]);

            $this->invoices->create($subscription, Invoice::REASON_SUBSCRIBE, $now, $end, [
                $this->periodLine($plan, $now, $end),
            ], $now);

            return $subscription->fresh();
        });
    }

    /** Cancels now (voiding open invoices) or at the end of the paid period. */
    public function cancel(Subscription $subscription, bool $atPeriodEnd, CarbonImmutable $now): Subscription
    {
        return DB::transaction(function () use ($subscription, $atPeriodEnd, $now) {
            $sub = $this->lock($subscription);
            if ($sub->status === SubscriptionStatus::Canceled) {
                throw new BillingException('This subscription is already canceled.');
            }

            if ($atPeriodEnd) {
                $sub->update(['cancel_at_period_end' => true, 'pending_plan_id' => null]);
            } else {
                $sub->update(['status' => SubscriptionStatus::Canceled, 'canceled_at' => $now]);
                $sub->invoices()->where('status', InvoiceStatus::Open)->update(['status' => InvoiceStatus::Void]);
            }

            return $sub->fresh();
        });
    }

    /** Takes back a cancellation that was set for the end of the period. */
    public function resume(Subscription $subscription): Subscription
    {
        return DB::transaction(function () use ($subscription) {
            $sub = $this->lock($subscription);
            if ($sub->status === SubscriptionStatus::Canceled || ! $sub->cancel_at_period_end) {
                throw new BillingException('Only a subscription set to cancel at period end can be resumed.');
            }
            $sub->update(['cancel_at_period_end' => false]);

            return $sub->fresh();
        });
    }

    /**
     * Upgrades take effect now and are prorated: a credit for the unused time on the old
     * plan and a charge for the same time on the new one. Downgrades and interval changes
     * wait for the next renewal, so the customer keeps what they already paid for.
     *
     * @return array{0: Subscription, 1: ?Invoice}
     */
    public function changePlan(Subscription $subscription, Plan $newPlan, CarbonImmutable $now): array
    {
        return DB::transaction(function () use ($subscription, $newPlan, $now) {
            $sub = $this->lock($subscription);
            $old = $sub->plan;

            if ($sub->status === SubscriptionStatus::Canceled) {
                throw new BillingException('A canceled subscription cannot change plan.');
            }
            if (! $newPlan->active) {
                throw new BillingException('This plan is no longer available.');
            }
            if ($newPlan->is($old)) {
                throw new BillingException('The subscription is already on this plan.');
            }
            if ($newPlan->currency !== $old->currency) {
                throw new BillingException('Plans in a different currency cannot be switched to.');
            }

            $isUpgrade = $newPlan->interval === $old->interval && $newPlan->price_cents > $old->price_cents;
            if (! $isUpgrade) {
                $sub->update(['pending_plan_id' => $newPlan->id, 'cancel_at_period_end' => false]);

                return [$sub->fresh(), null];
            }

            $start = $sub->current_period_start;
            $end = $sub->current_period_end;
            $remaining = max(0, $end->getTimestamp() - $now->getTimestamp());
            $length = max(1, $end->getTimestamp() - $start->getTimestamp());
            $credit = (int) round($old->price_cents * $remaining / $length);
            $charge = (int) round($newPlan->price_cents * $remaining / $length);

            $sub->update(['plan_id' => $newPlan->id, 'pending_plan_id' => null, 'cancel_at_period_end' => false]);
            $sub->load('plan');

            $invoice = $this->invoices->create($sub, Invoice::REASON_UPGRADE, $now, $end, [
                ['description' => "Unused time on {$old->name}", 'amount_cents' => -$credit],
                ['description' => "Remaining time on {$newPlan->name}", 'amount_cents' => $charge],
            ], $now);

            return [$sub->fresh(), $invoice];
        });
    }

    /**
     * Renews every subscription whose period has ended: applies scheduled cancellations and
     * plan changes, moves the period forward and invoices it. Safe to run more than once.
     */
    public function renewDue(CarbonImmutable $now): int
    {
        $ids = Subscription::query()
            ->whereIn('status', [SubscriptionStatus::Active, SubscriptionStatus::PastDue])
            ->where('current_period_end', '<=', $now)
            ->pluck('id');

        $renewed = 0;
        foreach ($ids as $id) {
            // One transaction per subscription, so one failure doesn't hold back the rest.
            $renewed += DB::transaction(function () use ($id, $now) {
                $sub = Subscription::whereKey($id)->lockForUpdate()->first();
                if (! $sub || $sub->status === SubscriptionStatus::Canceled || $sub->current_period_end->greaterThan($now)) {
                    return 0; // another worker got here first
                }

                // Catch up on every period that ended, e.g. after downtime.
                while ($sub->current_period_end->lessThanOrEqualTo($now)) {
                    if ($sub->cancel_at_period_end) {
                        $sub->update(['status' => SubscriptionStatus::Canceled, 'canceled_at' => $sub->current_period_end]);

                        return 1;
                    }
                    $this->renewOnce($sub, $now);
                }

                return 1;
            });
        }

        return $renewed;
    }

    /** Marks subscriptions past due when an invoice is unpaid after its due date. */
    public function markOverdue(CarbonImmutable $now): int
    {
        return Subscription::query()
            ->where('status', SubscriptionStatus::Active)
            ->whereHas('invoices', fn ($q) => $q->where('status', InvoiceStatus::Open)->where('due_at', '<', $now))
            ->update(['status' => SubscriptionStatus::PastDue]);
    }

    private function renewOnce(Subscription $sub, CarbonImmutable $now): void
    {
        $start = $sub->current_period_end;
        $anchor = $sub->billing_anchor;

        if ($sub->pending_plan_id) {
            $next = $sub->pendingPlan;
            if ($next->interval !== $sub->plan->interval) {
                $anchor = $start; // a new interval starts a new cycle
            }
            $sub->plan_id = $next->id;
            $sub->pending_plan_id = null;
        }

        $sub->billing_anchor = $anchor;
        $sub->current_period_start = $start;
        $sub->current_period_end = BillingPeriod::nextBoundary($anchor, $sub->plan()->first()->interval, $start);
        $sub->save();
        $sub->load('plan');

        $this->invoices->create($sub, Invoice::REASON_RENEWAL, $start, $sub->current_period_end, [
            $this->periodLine($sub->plan, $start, $sub->current_period_end),
        ], $now);
    }

    private function lock(Subscription $subscription): Subscription
    {
        return Subscription::with('plan')->whereKey($subscription->id)->lockForUpdate()->firstOrFail();
    }

    /** @return array{description: string, amount_cents: int} */
    private function periodLine(Plan $plan, CarbonImmutable $start, CarbonImmutable $end): array
    {
        return [
            'description' => sprintf('%s (%s to %s)', $plan->name, $start->toDateString(), $end->toDateString()),
            'amount_cents' => $plan->price_cents,
        ];
    }
}
