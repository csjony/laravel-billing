<?php

namespace App\Billing;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\SubscriptionStatus;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\PaymentAttempt;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\SubscriptionEvent as Event;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class SubscriptionService
{
    /** Subscriptions the last renewal run couldn't process; each is in the error log. */
    public int $errors = 0;

    public function __construct(private readonly InvoiceGenerator $invoices) {}

    /**
     * Starts a subscription. On a plan with a trial, a first-time customer starts trialing and
     * is invoiced when the trial ends; otherwise the first period is invoiced now.
     */
    public function subscribe(Customer $customer, Plan $plan, CarbonImmutable $now, int $quantity = 1, ?Coupon $coupon = null, bool $trial = true): Subscription
    {
        if (! $plan->active) {
            throw new BillingException('This plan is no longer available.');
        }
        $this->checkQuantity($plan, $quantity);

        return DB::transaction(function () use ($customer, $plan, $now, $quantity, $coupon, $trial) {
            // Lock the customer so two requests can't both start a subscription.
            Customer::whereKey($customer->id)->lockForUpdate()->first();
            if ($customer->subscriptions()->where('status', '!=', SubscriptionStatus::Canceled)->exists()) {
                throw new BillingException('This customer already has a subscription. Change its plan instead.');
            }
            $returning = $customer->subscriptions()->exists();
            if ($coupon) {
                $this->redeem($coupon);
            }

            if ($trial && $plan->trial_days > 0 && ! $returning) {
                $ends = $now->addDays($plan->trial_days);
                $sub = $customer->subscriptions()->create([
                    'plan_id' => $plan->id, 'quantity' => $quantity, 'status' => SubscriptionStatus::Trialing,
                    'billing_anchor' => $ends, 'current_period_start' => $now, 'current_period_end' => $ends,
                    'trial_ends_at' => $ends, 'coupon_id' => $coupon?->id, 'mrr_cents' => 0,
                ]);
                $this->event($sub, Event::TRIAL_STARTED, 0, $now, ['plan' => $plan->code, 'trial_days' => $plan->trial_days]);

                return $sub->fresh();
            }

            $end = BillingPeriod::nextBoundary($now, $plan->interval, $now);
            $sub = $customer->subscriptions()->create([
                'plan_id' => $plan->id, 'quantity' => $quantity, 'status' => SubscriptionStatus::Active,
                'billing_anchor' => $now, 'current_period_start' => $now, 'current_period_end' => $end,
                'coupon_id' => $coupon?->id, 'discount_ends_at' => $coupon?->endsAt($now),
            ]);
            $sub->load('plan', 'coupon');
            $this->invoices->create($sub, Invoice::REASON_SUBSCRIBE, $now, $end, $this->periodLines($sub, $now, $end), $now);
            $this->event($sub, $returning ? Event::REACTIVATION : Event::NEW, $this->mrr($sub, $now), $now, ['plan' => $plan->code, 'quantity' => $quantity]);

            return $sub->fresh();
        });
    }

    /** Cancels now (voiding open invoices) or at the end of the paid period. */
    public function cancel(Subscription $subscription, bool $atPeriodEnd, CarbonImmutable $now, ?string $reason = null): Subscription
    {
        return DB::transaction(function () use ($subscription, $atPeriodEnd, $now, $reason) {
            $sub = $this->lock($subscription);
            if ($sub->status === SubscriptionStatus::Canceled) {
                throw new BillingException('This subscription is already canceled.');
            }

            if ($atPeriodEnd && $sub->status !== SubscriptionStatus::Trialing) {
                $sub->update(['cancel_at_period_end' => true, 'pending_plan_id' => null, 'pending_quantity' => null, 'cancel_reason' => $reason]);
                $this->event($sub, Event::CANCEL_SCHEDULED, $sub->mrr_cents, $now, ['at' => $sub->current_period_end->toIso8601String(), 'reason' => $reason]);
            } else {
                $this->endNow($sub, $now, $reason ?? ($sub->status === SubscriptionStatus::Trialing ? 'trial_canceled' : null));
            }

            return $sub->fresh();
        });
    }

    private function endNow(Subscription $sub, CarbonImmutable $now, ?string $reason): void
    {
        $trialing = $sub->status === SubscriptionStatus::Trialing;
        $sub->update(['status' => SubscriptionStatus::Canceled, 'canceled_at' => $now, 'cancel_reason' => $reason]);
        // An invoice whose card is being charged this moment stays open until the answer is in.
        $sub->invoices()->where('status', InvoiceStatus::Open)
            ->whereDoesntHave('attempts', fn ($q) => $q->where('status', PaymentAttempt::PROCESSING))
            ->update(['status' => InvoiceStatus::Void, 'next_attempt_at' => null]);
        $this->event($sub, $trialing ? Event::TRIAL_EXPIRED : Event::CHURN, 0, $now, ['reason' => $reason]);
    }

    /** Takes back a cancellation that was set for the end of the period. */
    public function resume(Subscription $subscription, ?CarbonImmutable $now = null): Subscription
    {
        $now ??= CarbonImmutable::now();

        return DB::transaction(function () use ($subscription, $now) {
            $sub = $this->lock($subscription);
            if ($sub->status === SubscriptionStatus::Canceled || ! $sub->cancel_at_period_end) {
                throw new BillingException('Only a subscription set to cancel at period end can be resumed.');
            }
            $sub->update(['cancel_at_period_end' => false, 'cancel_reason' => null]);
            $this->event($sub, Event::CANCEL_UNDONE, $sub->mrr_cents, $now);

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
    public function changePlan(Subscription $subscription, Plan $newPlan, CarbonImmutable $now, ?int $seats = null): array
    {
        return DB::transaction(function () use ($subscription, $newPlan, $now, $seats) {
            $sub = $this->lock($subscription);
            $old = $sub->plan;

            if ($sub->status === SubscriptionStatus::Canceled) {
                throw new BillingException('A canceled subscription cannot change plan.');
            }
            if (! $newPlan->active) {
                throw new BillingException('This plan is no longer available.');
            }
            if ($newPlan->is($old) && $sub->pending_plan_id && ($seats === null || $seats === $sub->quantity)) {
                // Choosing the current plan again takes back a change set for the renewal.
                $sub->update(['pending_plan_id' => null, 'pending_quantity' => null]);

                return [$sub->fresh(), null];
            }
            if ($newPlan->is($old)) {
                throw new BillingException('The subscription is already on this plan.');
            }
            if ($newPlan->currency !== $old->currency) {
                throw new BillingException('Plans in a different currency cannot be switched to.');
            }
            $quantity = $newPlan->per_seat ? ($seats ?? $sub->quantity) : 1;
            $this->checkQuantity($newPlan, $quantity);

            // During a trial nothing has been paid, so any change applies at once.
            if ($sub->status === SubscriptionStatus::Trialing) {
                $sub->update(['plan_id' => $newPlan->id, 'quantity' => $quantity]);

                return [$sub->fresh(), null];
            }

            $isUpgrade = $newPlan->interval === $old->interval
                && $newPlan->price_cents * $quantity > $old->price_cents * ($old->per_seat ? $sub->quantity : 1);
            if (! $isUpgrade) {
                $sub->update([
                    'pending_plan_id' => $newPlan->id, 'cancel_at_period_end' => false, 'cancel_reason' => null,
                    'pending_quantity' => $newPlan->per_seat && $quantity !== $sub->quantity ? $quantity : null,
                ]);

                return [$sub->fresh(), null];
            }

            // The credit is for what this period cost after its discount, not for the list price.
            $start = $sub->current_period_start;
            [$credit, $charge] = $this->prorate($sub,
                $this->discounted($sub, $old->price_cents * ($old->per_seat ? $sub->quantity : 1), $start),
                $this->discounted($sub, $newPlan->price_cents * $quantity, $now), $now);
            $sub->update(['plan_id' => $newPlan->id, 'quantity' => $quantity, 'pending_plan_id' => null, 'pending_quantity' => null, 'cancel_at_period_end' => false, 'cancel_reason' => null]);
            $sub->load('plan');

            $invoice = $this->invoices->create($sub, Invoice::REASON_UPGRADE, $now, $sub->current_period_end, [
                ['description' => "Unused time on {$old->name}", 'amount_cents' => -$credit],
                ['description' => "Remaining time on {$newPlan->name}", 'amount_cents' => $charge],
            ], $now);
            $this->event($sub, Event::UPGRADE, $this->mrr($sub, $now), $now, ['from' => $old->code, 'to' => $newPlan->code]);

            return [$sub->fresh(), $invoice];
        });
    }

    /**
     * Changes the number of seats on a per-seat plan. More seats are added now with a
     * prorated invoice; fewer seats take effect at the next renewal.
     *
     * @return array{0: Subscription, 1: ?Invoice}
     */
    public function changeQuantity(Subscription $subscription, int $quantity, CarbonImmutable $now): array
    {
        return DB::transaction(function () use ($subscription, $quantity, $now) {
            $sub = $this->lock($subscription);
            if ($sub->status === SubscriptionStatus::Canceled) {
                throw new BillingException('A canceled subscription cannot change seats.');
            }
            if (! $sub->plan->per_seat) {
                throw new BillingException('This plan is not priced per seat.');
            }
            $this->checkQuantity($sub->plan, $quantity);
            if ($quantity === $sub->quantity) {
                $sub->update(['pending_quantity' => null]);

                return [$sub->fresh(), null];
            }
            if ($sub->status === SubscriptionStatus::Trialing) {
                $sub->update(['quantity' => $quantity, 'pending_quantity' => null]);

                return [$sub->fresh(), null];
            }
            if ($quantity < $sub->quantity) {
                $sub->update(['pending_quantity' => $quantity]);

                return [$sub->fresh(), null];
            }

            $added = $quantity - $sub->quantity;
            $price = $sub->plan->price_cents;
            $more = $this->discounted($sub, $price * $quantity, $now) - $this->discounted($sub, $price * $sub->quantity, $now);
            [, $charge] = $this->prorate($sub, 0, $more, $now);
            $sub->update(['quantity' => $quantity, 'pending_quantity' => null]);
            $invoice = $this->invoices->create($sub, Invoice::REASON_SEATS, $now, $sub->current_period_end, [
                ['description' => sprintf('%d more %s on %s, for the rest of the period', $added, $added === 1 ? 'seat' : 'seats', $sub->plan->name), 'amount_cents' => $charge],
            ], $now);
            $this->event($sub, Event::SEATS_ADDED, $this->mrr($sub, $now), $now, ['from' => $quantity - $added, 'to' => $quantity]);

            return [$sub->fresh(), $invoice];
        });
    }

    /** Applies a coupon to the invoices from the next renewal on. */
    public function applyCoupon(Subscription $subscription, Coupon $coupon, CarbonImmutable $now): Subscription
    {
        return DB::transaction(function () use ($subscription, $coupon, $now) {
            $sub = $this->lock($subscription);
            if ($sub->status === SubscriptionStatus::Canceled) {
                throw new BillingException('A canceled subscription cannot take a coupon.');
            }
            if ($sub->coupon_id && ($sub->discount_ends_at === null || $sub->discount_ends_at->greaterThan($now))) {
                throw new BillingException('This subscription already has a discount.');
            }
            $this->redeem($coupon);
            $from = $sub->current_period_end; // the discount starts with the next invoice
            $sub->update(['coupon_id' => $coupon->id, 'discount_starts_at' => $from, 'discount_ends_at' => $coupon->endsAt($from)]);
            $sub->load('coupon');
            if ($sub->status !== SubscriptionStatus::Trialing && $coupon->duration !== Coupon::ONCE) {
                $this->event($sub, Event::DISCOUNT_ADDED, $this->mrr($sub, $from), $now, ['coupon' => $coupon->code]);
            }

            return $sub->fresh();
        });
    }

    /**
     * Renews every subscription whose period has ended: converts finished trials, applies
     * scheduled cancellations, plan and seat changes, ends expired discounts, moves the period
     * forward and invoices it. Safe to run more than once.
     */
    public function renewDue(CarbonImmutable $now): int
    {
        $ids = Subscription::query()
            ->whereIn('status', [SubscriptionStatus::Trialing, SubscriptionStatus::Active, SubscriptionStatus::PastDue])
            ->where('current_period_end', '<=', $now)
            ->pluck('id');

        $renewed = 0;
        foreach ($ids as $id) {
            // One transaction per subscription, so one failure doesn't hold back the rest.
            try {
                $renewed += DB::transaction(function () use ($id, $now) {
                    $sub = Subscription::with('plan', 'coupon')->whereKey($id)->lockForUpdate()->first();
                    if (! $sub || $sub->status === SubscriptionStatus::Canceled || $sub->current_period_end->greaterThan($now)) {
                        return 0; // another worker got here first
                    }

                    // Catch up on every period that ended, e.g. after downtime.
                    while ($sub->current_period_end->lessThanOrEqualTo($now)) {
                        if ($sub->cancel_at_period_end) {
                            $this->endNow($sub, $sub->current_period_end, $sub->cancel_reason);

                            return 1;
                        }
                        $this->renewOnce($sub, $now);
                    }

                    return 1;
                });
            } catch (Throwable $e) {
                $this->errors++;
                Log::error('billing.renewal_error', ['subscription_id' => $id, 'error' => $e->getMessage()]);
                report($e);
            }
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

    /**
     * Monthly recurring revenue of a subscription at a moment, after its discount. A discount
     * counts from the day it's agreed, even when it starts with the next invoice.
     */
    public static function mrrAt(Subscription $sub, CarbonImmutable $at): int
    {
        if (in_array($sub->status, [SubscriptionStatus::Canceled, SubscriptionStatus::Trialing], true)) {
            return 0;
        }
        $monthly = $sub->plan->monthlyCents($sub->quantity);
        $coupon = $sub->coupon;
        if ($coupon && $coupon->duration !== Coupon::ONCE && ($sub->discount_ends_at === null || $sub->discount_ends_at->greaterThan($at))) {
            $monthly -= $coupon->percent_off !== null
                ? $coupon->discountOn($monthly)
                : min($monthly, $sub->plan->interval->value === 'year' ? intdiv((int) $coupon->amount_off_cents, 12) : (int) $coupon->amount_off_cents);
        }

        return max(0, $monthly);
    }

    private function mrr(Subscription $sub, CarbonImmutable $at): int
    {
        return self::mrrAt($sub, $at);
    }

    private function renewOnce(Subscription $sub, CarbonImmutable $now): void
    {
        $start = $sub->current_period_end;
        $anchor = $sub->billing_anchor;
        $changes = [];

        if ($sub->status === SubscriptionStatus::Trialing) {
            $sub->status = SubscriptionStatus::Active;
            $sub->discount_ends_at = $sub->coupon?->endsAt($start);
            $changes[] = [Event::NEW, ['plan' => $sub->plan->code, 'from_trial' => true]];
        }
        if ($sub->pending_plan_id) {
            $next = $sub->pendingPlan;
            if ($next->interval !== $sub->plan->interval) {
                $anchor = $start; // a new interval starts a new cycle
            }
            $changes[] = [Event::DOWNGRADE, array_filter(['from' => $sub->plan->code, 'to' => $next->code, 'interval' => $next->interval !== $sub->plan->interval ? $next->interval->value : null])];
            $sub->plan_id = $next->id;
            $sub->pending_plan_id = null;
            if (! $next->per_seat) {
                $sub->quantity = 1;
            }
        }
        if ($sub->pending_quantity && ! $sub->plan()->first()->per_seat) {
            $sub->pending_quantity = null; // the new plan has no seats to remove
        }
        if ($sub->pending_quantity) {
            $changes[] = [Event::SEATS_REMOVED, ['from' => $sub->quantity, 'to' => $sub->pending_quantity]];
            $sub->quantity = $sub->pending_quantity;
            $sub->pending_quantity = null;
        }
        if ($sub->coupon_id && $sub->discount_ends_at && $sub->discount_ends_at->lessThanOrEqualTo($start)) {
            if ($sub->coupon->duration !== Coupon::ONCE) {
                $changes[] = [Event::DISCOUNT_ENDED, ['coupon' => $sub->coupon->code]];
            }
            $sub->coupon_id = null;
            $sub->discount_starts_at = null;
            $sub->discount_ends_at = null;
        }

        $sub->billing_anchor = $anchor;
        $sub->current_period_start = $start;
        $sub->current_period_end = BillingPeriod::nextBoundary($anchor, $sub->plan()->first()->interval, $start);
        $sub->save();
        $sub->load('plan', 'coupon');

        $reason = $changes && $changes[0][0] === Event::NEW ? Invoice::REASON_SUBSCRIBE : Invoice::REASON_RENEWAL;
        $this->invoices->create($sub, $reason, $start, $sub->current_period_end,
            $this->periodLines($sub, $start, $sub->current_period_end), $now);

        // All changes at one renewal become one event, typed by what changed most.
        if ($changes) {
            $after = $this->mrr($sub, $start);
            [$type, $detail] = $changes[0];
            if (in_array($type, [Event::DOWNGRADE, Event::UPGRADE], true)) {
                $type = $after > $sub->mrr_cents ? Event::UPGRADE : Event::DOWNGRADE;
            }
            $this->event($sub, $type, $after, $start, array_merge(...array_column($changes, 1)));
        }
    }

    /** The period's plan line, and a discount line while a coupon applies. */
    private function periodLines(Subscription $sub, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $plan = $sub->plan;
        $amount = $plan->price_cents * ($plan->per_seat ? $sub->quantity : 1);
        $label = $plan->per_seat ? sprintf('%s × %d %s', $plan->name, $sub->quantity, $sub->quantity === 1 ? 'seat' : 'seats') : $plan->name;
        $lines = [[
            'description' => sprintf('%s (%s to %s)', $label, $start->toDateString(), $end->toDateString()),
            'amount_cents' => $amount,
        ]];
        $off = $amount - $this->discounted($sub, $amount, $start);
        if ($coupon = $this->couponAt($sub, $start)) {
            $lines[] = ['description' => "{$coupon->name} ({$coupon->label()})", 'amount_cents' => -$off, 'discount' => true];
        }

        return $lines;
    }

    /** The coupon that applies to an invoice made at a moment. */
    private function couponAt(Subscription $sub, CarbonImmutable $at): ?Coupon
    {
        $started = $sub->discount_starts_at === null || $sub->discount_starts_at->lessThanOrEqualTo($at);
        $running = $sub->discount_ends_at === null || $sub->discount_ends_at->greaterThan($at);

        return $started && $running ? $sub->coupon : null;
    }

    /** A period's price after the discount that applies at a moment. */
    private function discounted(Subscription $sub, int $amount, CarbonImmutable $at): int
    {
        return $amount - ($this->couponAt($sub, $at)?->discountOn($amount) ?? 0);
    }

    /** @return array{0: int, 1: int} the credit for the old price and the charge for the new, for the time left */
    private function prorate(Subscription $sub, int $oldPrice, int $newPrice, CarbonImmutable $now): array
    {
        $start = $sub->current_period_start;
        $end = $sub->current_period_end;
        $remaining = max(0, $end->getTimestamp() - $now->getTimestamp());
        $length = max(1, $end->getTimestamp() - $start->getTimestamp());

        return [(int) round($oldPrice * $remaining / $length), (int) round($newPrice * $remaining / $length)];
    }

    private function checkQuantity(Plan $plan, int $quantity): void
    {
        if ($quantity < 1 || $quantity > 10_000 || (! $plan->per_seat && $quantity !== 1)) {
            throw new BillingException($plan->per_seat ? 'Seats must be between 1 and 10,000.' : 'This plan is not priced per seat.');
        }
    }

    private function redeem(Coupon $coupon): void
    {
        $locked = Coupon::whereKey($coupon->id)->lockForUpdate()->first();
        if (! $locked->active || ($locked->max_redemptions !== null && $locked->times_redeemed >= $locked->max_redemptions)) {
            throw new BillingException('This coupon can no longer be used.');
        }
        $locked->increment('times_redeemed');
    }

    /** Records something that happened to a subscription without changing its MRR. */
    public function recordEvent(Subscription $sub, string $type, CarbonImmutable $at, array $detail = []): void
    {
        $this->event($sub, $type, (int) $sub->mrr_cents, $at, $detail);
    }

    /** Records a change and stores the subscription's new MRR with it. */
    private function event(Subscription $sub, string $type, int $mrrAfter, CarbonImmutable $at, array $detail = []): void
    {
        $before = (int) $sub->mrr_cents;
        if ($sub->status === SubscriptionStatus::Canceled) {
            $mrrAfter = 0;
        }
        $sub->events()->create([
            'customer_id' => $sub->customer_id, 'type' => $type, 'mrr_before_cents' => $before,
            'mrr_after_cents' => $mrrAfter, 'mrr_delta_cents' => $mrrAfter - $before,
            'detail' => array_filter($detail, fn ($v) => $v !== null), 'occurred_at' => $at,
        ]);
        if ($before !== $mrrAfter) {
            $sub->forceFill(['mrr_cents' => $mrrAfter])->save();
        }
    }

    private function lock(Subscription $subscription): Subscription
    {
        return Subscription::with('plan', 'coupon')->whereKey($subscription->id)->lockForUpdate()->firstOrFail();
    }
}
