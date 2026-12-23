<?php

namespace App\Http\Controllers\Api;

use App\Billing\Collections\DunningService;
use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Metrics;
use App\Billing\SubscriptionService;
use App\Http\Controllers\Controller;
use App\Http\Resources\EventResource;
use App\Models\Invoice;
use App\Models\Subscription;
use App\Models\SubscriptionEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

class DashboardController extends Controller
{
    /** Everything the overview page shows, in one request. */
    public function __invoke(Metrics $metrics, SubscriptionService $subscriptions, DunningService $dunning)
    {
        $now = CarbonImmutable::now();

        // The demo has no scheduler, so it catches up on renewals and retries when someone looks.
        if (config('billing.demo') && Cache::add('demo:catch-up', true, 300)) {
            $subscriptions->renewDue($now);
            $dunning->collectNew($now);
            $dunning->retryDue($now);
        }

        return response()->json([
            'as_of' => $now,
            'overview' => $metrics->overview($now),
            'months' => $metrics->mrrByMonth($now, 12),
            'plans' => $metrics->planMix(),
            'aging' => $metrics->aging($now),
            'attention' => $this->attention($now),
            'activity' => EventResource::collection(SubscriptionEvent::with('customer')->latest('occurred_at')->latest('id')->limit(14)->get()),
        ]);
    }

    /** Things a billing person would look at today. */
    private function attention(CarbonImmutable $now): array
    {
        $retrying = Invoice::with('customer')->where('status', InvoiceStatus::Open)->where('attempt_count', '>', 0)->orderBy('next_attempt_at')->get()
            ->map(fn (Invoice $i) => [
                'kind' => 'retrying', 'invoice_id' => $i->id, 'number' => $i->number, 'customer' => ['id' => $i->customer->id, 'name' => $i->customer->name],
                'total_cents' => $i->total_cents, 'attempts' => $i->attempt_count, 'next_attempt_at' => $i->next_attempt_at,
                'last_failure' => $i->attempts()->latest('id')->value('failure_code'),
            ]);
        $canceling = Subscription::with('customer', 'plan')->where('cancel_at_period_end', true)->where('status', '!=', SubscriptionStatus::Canceled)
            ->orderBy('current_period_end')->limit(8)->get()
            ->map(fn (Subscription $s) => [
                'kind' => 'canceling', 'subscription_id' => $s->id, 'customer' => ['id' => $s->customer->id, 'name' => $s->customer->name],
                'plan' => $s->plan->name, 'mrr_cents' => $s->mrr_cents, 'ends_at' => $s->current_period_end, 'reason' => $s->cancel_reason,
            ]);
        $trials = Subscription::with('customer', 'plan')->where('status', SubscriptionStatus::Trialing)->where('trial_ends_at', '<=', $now->addDays(7))
            ->orderBy('trial_ends_at')->limit(8)->get()
            ->map(fn (Subscription $s) => [
                'kind' => 'trial_ending', 'subscription_id' => $s->id, 'customer' => ['id' => $s->customer->id, 'name' => $s->customer->name],
                'plan' => $s->plan->name, 'seats' => $s->quantity, 'ends_at' => $s->trial_ends_at,
                'value_cents' => $s->plan->monthlyCents($s->quantity),
            ]);

        return ['retrying' => $retrying, 'canceling' => $canceling, 'trials' => $trials];
    }
}
