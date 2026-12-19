<?php

namespace App\Billing\Payments;

use App\Billing\BillingException;
use App\Billing\Enums\InvoiceStatus;
use App\Models\Invoice;

final class InvoicePaymentService
{
    public function __construct(private readonly PaymentGateway $gateway) {}

    /** Starts collecting an invoice. The client secret goes to the browser for Stripe.js to confirm. */
    public function start(Invoice $invoice): PaymentIntent
    {
        if ($invoice->status !== InvoiceStatus::Open) {
            throw new BillingException('Only open invoices can be paid.');
        }

        $intent = $this->gateway->createPaymentIntent($invoice);
        $invoice->update(['stripe_payment_intent_id' => $intent->id]);

        return $intent;
    }
}
