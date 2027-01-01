<?php

namespace App\Billing;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\SubscriptionStatus;
use App\Models\Invoice;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\SubscriptionEvent as Event;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Revenue reports. MRR is rebuilt from the subscription events: each event stores how much
 * it changed a subscription's MRR, so the MRR at any moment is the sum of the changes before it.
 */
final class Metrics
{
    /** Event types that start or end a customer's revenue; every other change is expansion or contraction. */
    private const STARTS = [Event::NEW];

    private const RETURNS = [Event::REACTIVATION];

    private const ENDS = [Event::CHURN];

    public function mrrAt(CarbonImmutable $at): int
    {
        return (int) Event::where('occurred_at', '<=', $at)->sum('mrr_delta_cents');
    }

    /** Headline numbers for the dashboard. */
    public function overview(CarbonImmutable $now): array
    {
        $mrr = (int) Subscription::where('status', '!=', SubscriptionStatus::Canceled)->sum('mrr_cents');
        $monthAgo = $now->subDays(30);
        $mrrMonthAgo = $this->mrrAt($monthAgo);
        $paying = Subscription::whereIn('status', [SubscriptionStatus::Active, SubscriptionStatus::PastDue])->where('mrr_cents', '>', 0)->count();
        $payingMonthAgo = $this->payingAt($monthAgo);

        $moves = $this->movements($monthAgo, $now);
        $churned = Event::whereIn('type', self::ENDS)->whereBetween('occurred_at', [$monthAgo, $now])->where('mrr_before_cents', '>', 0)->count();

        $trials = $this->trialConversion($now->subDays(90), $now);
        $collected = (int) DB::table('payment_attempts')->where('status', 'succeeded')->whereBetween('attempted_at', [$monthAgo, $now])->sum('amount_cents');
        $refunded = (int) DB::table('credit_notes')->where('status', '!=', 'failed')->whereBetween('created_at', [$monthAgo, $now])->sum('amount_cents');
        $dunning = Invoice::where('status', InvoiceStatus::Open)->where('attempt_count', '>', 0);

        return [
            'mrr_cents' => $mrr,
            'arr_cents' => $mrr * 12,
            'mrr_change_cents' => $mrr - $mrrMonthAgo,
            'mrr_change_pct' => $mrrMonthAgo > 0 ? round(($mrr - $mrrMonthAgo) * 100 / $mrrMonthAgo, 1) : null,
            'paying_customers' => $paying,
            'paying_change' => $paying - $payingMonthAgo,
            'arpa_cents' => $paying > 0 ? intdiv($mrr, $paying) : 0,
            'trialing' => Subscription::where('status', SubscriptionStatus::Trialing)->count(),
            'trial_conversion_pct' => $trials['rate'],
            'customer_churn_pct' => $payingMonthAgo > 0 ? round($churned * 100 / $payingMonthAgo, 1) : null,
            'revenue_churn_pct' => $mrrMonthAgo > 0 ? round(-($moves['churn'] + $moves['contraction']) * 100 / $mrrMonthAgo, 1) : null,
            'net_new_mrr_cents' => array_sum($moves),
            'movements_30d' => $moves,
            'collected_30d_cents' => $collected,
            'refunded_30d_cents' => $refunded,
            'outstanding_cents' => (int) Invoice::where('status', InvoiceStatus::Open)->sum('total_cents'),
            'in_retry' => (clone $dunning)->count(),
            'in_retry_cents' => (int) (clone $dunning)->sum('total_cents'),
            'recovered_30d_cents' => $this->recovered($monthAgo, $now),
            'written_off_30d_cents' => (int) Invoice::where('status', InvoiceStatus::Uncollectible)->whereBetween('updated_at', [$monthAgo, $now])->sum('total_cents'),
        ];
    }

    /** MRR at the end of each of the last $months months, with what moved it. */
    public function mrrByMonth(CarbonImmutable $now, int $months = 12): array
    {
        $out = [];
        for ($i = $months - 1; $i >= 0; $i--) {
            $start = $now->startOfMonth()->subMonthsNoOverflow($i);
            $end = $i === 0 ? $now : $start->endOfMonth();
            $out[] = [
                'month' => $start->format('Y-m'),
                'mrr_cents' => $this->mrrAt($end),
                'paying_customers' => $this->payingAt($end),
                'movements' => $this->movements($start, $end),
                'collected_cents' => (int) DB::table('payment_attempts')->where('status', 'succeeded')->whereBetween('attempted_at', [$start, $end])->sum('amount_cents'),
            ];
        }

        return $out;
    }

    /** @return array{new: int, expansion: int, reactivation: int, contraction: int, churn: int} */
    public function movements(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = Event::whereBetween('occurred_at', [$from, $to])->where('mrr_delta_cents', '!=', 0)
            ->selectRaw('type, mrr_delta_cents > 0 as up, sum(mrr_delta_cents) as total')
            ->groupBy('type', DB::raw('mrr_delta_cents > 0'))->get();

        $out = ['new' => 0, 'expansion' => 0, 'reactivation' => 0, 'contraction' => 0, 'churn' => 0];
        foreach ($rows as $row) {
            $key = match (true) {
                in_array($row->type, self::STARTS, true) => 'new',
                in_array($row->type, self::RETURNS, true) => 'reactivation',
                in_array($row->type, self::ENDS, true) => 'churn',
                (bool) $row->up => 'expansion',
                default => 'contraction',
            };
            $out[$key] += (int) $row->total;
        }

        return $out;
    }

    /** MRR and paying customers per plan. */
    public function planMix(): array
    {
        return Plan::query()->orderBy('tier')->orderBy('interval')->get()->map(function (Plan $plan) {
            $subs = Subscription::where('plan_id', $plan->id)->where('status', '!=', SubscriptionStatus::Canceled);

            return [
                'code' => $plan->code, 'name' => $plan->name, 'interval' => $plan->interval,
                'subscriptions' => (clone $subs)->where('status', '!=', SubscriptionStatus::Trialing)->count(),
                'trialing' => (clone $subs)->where('status', SubscriptionStatus::Trialing)->count(),
                'seats' => (int) (clone $subs)->sum('quantity'),
                'mrr_cents' => (int) (clone $subs)->sum('mrr_cents'),
            ];
        })->all();
    }

    /** Open invoices by how long they've been unpaid since they were issued. */
    public function aging(CarbonImmutable $now): array
    {
        $buckets = ['current' => [0, 0], '1_30' => [0, 0], '31_60' => [0, 0], 'over_60' => [0, 0]];
        foreach (Invoice::where('status', InvoiceStatus::Open)->get(['total_cents', 'due_at']) as $invoice) {
            $late = (int) $invoice->due_at->diffInDays($now, false);
            $key = match (true) {
                $late <= 0 => 'current',
                $late <= 30 => '1_30',
                $late <= 60 => '31_60',
                default => 'over_60',
            };
            $buckets[$key][0]++;
            $buckets[$key][1] += $invoice->total_cents;
        }

        return array_map(fn ($b) => ['count' => $b[0], 'cents' => $b[1]], $buckets);
    }

    /** Of the trials that ended in the window, how many became paying. */
    public function trialConversion(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $converted = Event::where('type', Event::NEW)->whereBetween('occurred_at', [$from, $to])->where('detail->from_trial', true)->count();
        $expired = Event::where('type', Event::TRIAL_EXPIRED)->whereBetween('occurred_at', [$from, $to])->count();
        $total = $converted + $expired;

        return ['converted' => $converted, 'expired' => $expired, 'rate' => $total > 0 ? round($converted * 100 / $total, 1) : null];
    }

    private function payingAt(CarbonImmutable $at): int
    {
        // A subscription pays at a moment when its latest event before then left it with MRR.
        return (int) DB::table('subscription_events as e')
            ->where('e.occurred_at', '<=', $at)
            ->whereRaw('e.id = (select max(e2.id) from subscription_events e2 where e2.subscription_id = e.subscription_id and e2.occurred_at <= ? and e2.mrr_delta_cents <> 0)', [$at])
            ->where('e.mrr_after_cents', '>', 0)
            ->count();
    }

    private function recovered(CarbonImmutable $from, CarbonImmutable $to): int
    {
        return (int) DB::table('payment_attempts as a')->join('invoices as i', 'i.id', '=', 'a.invoice_id')
            ->where('a.status', 'succeeded')->where('i.attempt_count', '>', 1)
            ->whereBetween('a.attempted_at', [$from, $to])->sum('a.amount_cents');
    }
}
