<?php

namespace App\Http\Controllers\Api;

use App\Billing\Collections\DunningService;
use App\Billing\Enums\InvoiceStatus;
use App\Billing\Payments\InvoicePaymentService;
use App\Billing\RefundService;
use App\Http\Controllers\Controller;
use App\Http\Resources\InvoiceResource;
use App\Models\Invoice;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

class InvoiceController extends Controller
{
    /** Invoices, newest first. Views: open, retrying, paid, refunded, uncollectible, void. */
    public function index(Request $request)
    {
        $data = $request->validate([
            'view' => ['sometimes', 'nullable', 'in:open,retrying,paid,refunded,uncollectible,void'],
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        $query = Invoice::query()->with('customer');
        if ($q = trim((string) ($data['q'] ?? ''))) {
            $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $q).'%';
            $query->where(fn ($w) => $w->where('number', 'ilike', $like)
                ->orWhereHas('customer', fn ($c) => $c->where('name', 'ilike', $like)->orWhere('email', 'ilike', $like)));
        }
        $counts = [
            'all' => (clone $query)->count(),
            'open' => (clone $query)->where('status', InvoiceStatus::Open)->count(),
            'retrying' => (clone $query)->where('status', InvoiceStatus::Open)->where('attempt_count', '>', 0)->count(),
            'paid' => (clone $query)->where('status', InvoiceStatus::Paid)->count(),
            'refunded' => (clone $query)->where('amount_refunded_cents', '>', 0)->count(),
            'uncollectible' => (clone $query)->where('status', InvoiceStatus::Uncollectible)->count(),
            'void' => (clone $query)->where('status', InvoiceStatus::Void)->count(),
        ];

        match ($data['view'] ?? null) {
            'open' => $query->where('status', InvoiceStatus::Open),
            'retrying' => $query->where('status', InvoiceStatus::Open)->where('attempt_count', '>', 0),
            'paid' => $query->where('status', InvoiceStatus::Paid),
            'refunded' => $query->where('amount_refunded_cents', '>', 0),
            'uncollectible' => $query->where('status', InvoiceStatus::Uncollectible),
            'void' => $query->where('status', InvoiceStatus::Void),
            default => null,
        };

        return InvoiceResource::collection($query->latest('id')->paginate(30)->withQueryString())->additional(['counts' => $counts]);
    }

    public function show(Invoice $invoice)
    {
        return new InvoiceResource($invoice->load('lines', 'customer', 'attempts', 'creditNotes'));
    }

    /** Starts payment and returns the client secret for Stripe.js on the customer's page. */
    public function pay(Invoice $invoice, InvoicePaymentService $payments)
    {
        $intent = $payments->start($invoice);

        return response()->json([
            'payment_intent_id' => $intent->id,
            'client_secret' => $intent->clientSecret,
            'status' => $intent->status,
        ]);
    }

    /** Charges the card on file now instead of waiting for the next retry. */
    public function retry(Invoice $invoice, DunningService $dunning)
    {
        $invoice = $dunning->attempt($invoice, CarbonImmutable::now());

        return new InvoiceResource($invoice->load('lines', 'customer', 'attempts', 'creditNotes'));
    }

    public function refund(Request $request, Invoice $invoice, RefundService $refunds)
    {
        $data = $request->validate([
            'amount_cents' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'in:'.implode(',', RefundService::REASONS)],
            'memo' => ['sometimes', 'nullable', 'string', 'max:200'],
        ]);
        $refunds->refund($invoice, $data['amount_cents'], $data['reason'], CarbonImmutable::now(), $data['memo'] ?? null);

        return new InvoiceResource($invoice->fresh()->load('lines', 'customer', 'attempts', 'creditNotes'));
    }
}
