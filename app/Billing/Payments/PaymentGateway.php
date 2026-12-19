<?php

namespace App\Billing\Payments;

use App\Models\Invoice;

interface PaymentGateway
{
    /** Asks the provider to collect the invoice total. Retrying for the same invoice is safe. */
    public function createPaymentIntent(Invoice $invoice): PaymentIntent;
}
