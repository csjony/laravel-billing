<?php

namespace App\Http\Controllers\Api;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Payments\PaymentGateway;
use App\Http\Controllers\Controller;
use App\Http\Resources\CustomerResource;
use App\Http\Resources\EventResource;
use App\Http\Resources\InvoiceResource;
use App\Models\Customer;
use App\Models\Subscription;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CustomerController extends Controller
{
    private const STATUSES = ['trialing', 'active', 'past_due', 'canceled'];

    /** Customers with their current subscription; filter by status, search by name or email. */
    public function index(Request $request)
    {
        $data = $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'status' => ['sometimes', 'nullable', 'in:'.implode(',', self::STATUSES)],
            'sort' => ['sometimes', 'in:mrr,newest,name'],
        ]);

        $current = Subscription::selectRaw('distinct on (customer_id) customer_id, status, mrr_cents')->orderBy('customer_id')->orderByDesc('id');
        $query = Customer::query()
            ->leftJoinSub($current, 'cur', 'cur.customer_id', '=', 'customers.id')
            ->select('customers.*')
            ->with('currentSubscription.plan', 'currentSubscription.pendingPlan', 'currentSubscription.coupon');

        if ($q = trim((string) ($data['q'] ?? ''))) {
            $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $q).'%';
            $query->where(fn ($w) => $w->where('customers.name', 'ilike', $like)->orWhere('customers.email', 'ilike', $like));
        }
        $counts = (clone $query)->reorder()->getQuery()->cloneWithout(['columns', 'orders'])
            ->selectRaw('cur.status, count(*) as n')->groupBy('cur.status')->pluck('n', 'status');
        if ($status = $data['status'] ?? null) {
            $query->where('cur.status', $status);
        }

        match ($data['sort'] ?? 'mrr') {
            'newest' => $query->orderByDesc('customers.id'),
            'name' => $query->orderBy('customers.name'),
            default => $query->orderByRaw('coalesce(cur.mrr_cents, 0) desc')->orderBy('customers.name'),
        };

        return CustomerResource::collection($query->paginate(25)->withQueryString())->additional([
            'counts' => collect(self::STATUSES)->mapWithKeys(fn ($s) => [$s => (int) ($counts[$s] ?? 0)])->put('all', (int) $counts->sum()),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'email' => ['required', 'email', 'max:254', 'unique:customers,email'],
            'country' => ['sometimes', 'nullable', 'string', 'size:2'],
        ]);

        return (new CustomerResource(Customer::create($data)))->response()->setStatusCode(201);
    }

    /** One customer: subscription, invoices, timeline and what they've paid so far. */
    public function show(Customer $customer)
    {
        $customer->load('subscriptions.plan', 'subscriptions.pendingPlan', 'subscriptions.coupon', 'currentSubscription.plan', 'currentSubscription.pendingPlan', 'currentSubscription.coupon');
        $paid = (int) $customer->invoices()->where('status', InvoiceStatus::Paid)->sum(DB::raw('total_cents - amount_refunded_cents'));

        return (new CustomerResource($customer))->additional([
            'lifetime_paid_cents' => $paid,
            'invoices' => InvoiceResource::collection($customer->invoices()->with('attempts', 'creditNotes')->latest('id')->limit(36)->get()),
            'events' => EventResource::collection($customer->events()->latest('occurred_at')->latest('id')->limit(100)->get()),
        ]);
    }

    public function invoices(Customer $customer)
    {
        return InvoiceResource::collection($customer->invoices()->with('lines')->latest('id')->paginate(20));
    }

    /** Starts saving a card. The browser finishes it with Stripe.js, so no card number comes here. */
    public function setupIntent(Customer $customer, PaymentGateway $gateway)
    {
        $intent = $gateway->createSetupIntent($customer);

        return response()->json(['setup_intent_id' => $intent->id, 'client_secret' => $intent->clientSecret, 'status' => $intent->status]);
    }

    /**
     * Saves the card on file: the one a finished SetupIntent confirmed, as Stripe describes it.
     * The simulated card network has no cards to confirm, so there the brand and the last four
     * digits are enough.
     */
    public function updateCard(Request $request, Customer $customer, PaymentGateway $gateway)
    {
        if (config('billing.collector') === 'simulated') {
            $data = $request->validate([
                'brand' => ['required', 'in:visa,mastercard,amex'],
                'last4' => ['required', 'digits:4'],
            ]);
            $customer->update(['card_brand' => $data['brand'], 'card_last4' => $data['last4']]);
        } else {
            $data = $request->validate(['setup_intent' => ['required', 'string', 'regex:/^seti_[A-Za-z0-9]+$/']]);
            $card = $gateway->savedCard($customer, $data['setup_intent']);
            $customer->update(['stripe_payment_method_id' => $card->paymentMethodId, 'card_brand' => $card->brand, 'card_last4' => $card->last4]);
        }

        return new CustomerResource($customer);
    }
}
