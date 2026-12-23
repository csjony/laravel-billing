<?php

namespace App\Http\Controllers\Api;

use App\Billing\Collections\DunningService;
use App\Billing\SubscriptionService;
use App\Http\Controllers\Controller;
use App\Http\Resources\InvoiceResource;
use App\Http\Resources\SubscriptionResource;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\Plan;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

class SubscriptionController extends Controller
{
    private const REASONS = 'too_expensive,not_using,switched_tool,missing_feature,company_closed,other';

    public function __construct(
        private readonly SubscriptionService $subscriptions,
        private readonly DunningService $dunning,
    ) {}

    public function store(Request $request, Customer $customer)
    {
        $data = $request->validate([
            'plan' => ['required', 'string', 'exists:plans,code'],
            'seats' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'coupon' => ['sometimes', 'nullable', 'string', 'exists:coupons,code'],
            'trial' => ['sometimes', 'boolean'],
        ]);
        $plan = Plan::where('code', $data['plan'])->firstOrFail();
        $coupon = ! empty($data['coupon']) ? Coupon::where('code', $data['coupon'])->firstOrFail() : null;
        $now = CarbonImmutable::now();

        $subscription = $this->subscriptions->subscribe($customer, $plan, $now, $data['seats'] ?? 1, $coupon, $data['trial'] ?? true);
        $this->collect($now);

        return (new SubscriptionResource($subscription->fresh()->load('plan', 'coupon')))->response()->setStatusCode(201);
    }

    public function show(Subscription $subscription)
    {
        return new SubscriptionResource($subscription->load('plan', 'pendingPlan', 'coupon'));
    }

    public function cancel(Request $request, Subscription $subscription)
    {
        $data = $request->validate([
            'at_period_end' => ['sometimes', 'boolean'],
            'reason' => ['sometimes', 'nullable', 'in:'.self::REASONS],
        ]);
        $sub = $this->subscriptions->cancel($subscription, $data['at_period_end'] ?? true, CarbonImmutable::now(), $data['reason'] ?? null);

        return new SubscriptionResource($sub->load('plan', 'pendingPlan', 'coupon'));
    }

    public function resume(Subscription $subscription)
    {
        return new SubscriptionResource($this->subscriptions->resume($subscription)->load('plan', 'pendingPlan', 'coupon'));
    }

    public function changePlan(Request $request, Subscription $subscription)
    {
        $data = $request->validate([
            'plan' => ['required', 'string', 'exists:plans,code'],
            'seats' => ['sometimes', 'integer', 'min:1', 'max:10000'],
        ]);
        $plan = Plan::where('code', $data['plan'])->firstOrFail();
        $now = CarbonImmutable::now();

        [$sub, $invoice] = $this->subscriptions->changePlan($subscription, $plan, $now, $data['seats'] ?? null);

        return $this->withInvoice($sub, $invoice, $now);
    }

    public function changeSeats(Request $request, Subscription $subscription)
    {
        $data = $request->validate(['seats' => ['required', 'integer', 'min:1', 'max:10000']]);
        $now = CarbonImmutable::now();

        [$sub, $invoice] = $this->subscriptions->changeQuantity($subscription, $data['seats'], $now);

        return $this->withInvoice($sub, $invoice, $now);
    }

    public function applyCoupon(Request $request, Subscription $subscription)
    {
        $data = $request->validate(['coupon' => ['required', 'string', 'exists:coupons,code']]);
        $coupon = Coupon::where('code', $data['coupon'])->firstOrFail();

        $sub = $this->subscriptions->applyCoupon($subscription, $coupon, CarbonImmutable::now());

        return new SubscriptionResource($sub->load('plan', 'pendingPlan', 'coupon'));
    }

    private function withInvoice(Subscription $sub, $invoice, CarbonImmutable $now)
    {
        if ($invoice) {
            $this->collect($now);
            $invoice = $invoice->fresh(['lines', 'attempts']);
        }

        return response()->json([
            'subscription' => new SubscriptionResource($sub->fresh()->load('plan', 'pendingPlan', 'coupon')),
            'invoice' => $invoice ? new InvoiceResource($invoice) : null,
        ]);
    }

    /** Charges new invoices straight away, the way a card on file is charged at checkout. */
    private function collect(CarbonImmutable $now): void
    {
        if (config('billing.auto_collect')) {
            $this->dunning->collectNew($now);
        }
    }
}
