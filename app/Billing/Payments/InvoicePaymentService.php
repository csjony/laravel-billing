<?php

namespace App\Billing\Payments;

use App\Billing\BillingException;
use App\Billing\Enums\InvoiceStatus;
use App\Models\Invoice;
use App\Models\PaymentAttempt;

final class InvoicePaymentService
{
    public function __construct(private readonly PaymentGateway $gateway) {}

    /** Starts collecting an invoice. The client secret goes to the browser for Stripe.js to confirm. */
    public function start(Invoice $invoice): PaymentIntent
    {
        if ($invoice->status !== InvoiceStatus::Open) {
            throw new BillingException('Only open invoices can be paid.');
        }
        if ($invoice->attempts()->where('status', PaymentAttempt::PROCESSING)->exists()) {
            throw new BillingException('The card on file is being charged for this invoice right now.');
        }

        // One intent per invoice: opening the page again tomorrow continues the same payment
        // instead of starting a second one that could be paid as well.
        if ($invoice->stripe_payment_intent_id) {
            $intent = $this->gateway->retrievePaymentIntent($invoice->stripe_payment_intent_id);
            if (in_array($intent->status, ['succeeded', 'processing', 'requires_capture'], true)) {
                throw new BillingException('This invoice has been paid and is waiting for confirmation.');
            }
            if ($intent->status !== 'canceled') {
                return $intent;
            }
        }

        $intent = $this->gateway->createPaymentIntent($invoice);
        $invoice->update(['stripe_payment_intent_id' => $intent->id]);

        return $intent;
    }
}
