<?php

namespace App\Http\Controllers\Api;

use App\Billing\SubscriptionService;
use App\Http\Controllers\Controller;
use App\Http\Resources\InvoiceResource;
use App\Http\Resources\SubscriptionResource;
use App\Models\Customer;
use App\Models\Plan;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

class SubscriptionController extends Controller
{
    public function __construct(private readonly SubscriptionService $subscriptions) {}

    public function store(Request $request, Customer $customer)
    {
        $data = $request->validate(['plan' => ['required', 'string', 'exists:plans,code']]);
        $plan = Plan::where('code', $data['plan'])->firstOrFail();

        $subscription = $this->subscriptions->subscribe($customer, $plan, CarbonImmutable::now());

        return (new SubscriptionResource($subscription->load('plan')))->response()->setStatusCode(201);
    }

    public function show(Subscription $subscription)
    {
        return new SubscriptionResource($subscription->load('plan', 'pendingPlan'));
    }

    public function cancel(Request $request, Subscription $subscription)
    {
        $data = $request->validate(['at_period_end' => ['sometimes', 'boolean']]);
        $sub = $this->subscriptions->cancel($subscription, $data['at_period_end'] ?? true, CarbonImmutable::now());

        return new SubscriptionResource($sub->load('plan'));
    }

    public function resume(Subscription $subscription)
    {
        return new SubscriptionResource($this->subscriptions->resume($subscription)->load('plan'));
    }

    public function changePlan(Request $request, Subscription $subscription)
    {
        $data = $request->validate(['plan' => ['required', 'string', 'exists:plans,code']]);
        $plan = Plan::where('code', $data['plan'])->firstOrFail();

        [$sub, $invoice] = $this->subscriptions->changePlan($subscription, $plan, CarbonImmutable::now());

        return response()->json([
            'subscription' => new SubscriptionResource($sub->load('plan', 'pendingPlan')),
            'invoice' => $invoice ? new InvoiceResource($invoice->load('lines')) : null,
        ]);
    }
}
