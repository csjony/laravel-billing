<?php

namespace App\Http\Controllers\Api;

use App\Billing\Payments\InvoicePaymentService;
use App\Http\Controllers\Controller;
use App\Http\Resources\InvoiceResource;
use App\Models\Invoice;

class InvoiceController extends Controller
{
    public function show(Invoice $invoice)
    {
        return new InvoiceResource($invoice->load('lines'));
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
}
