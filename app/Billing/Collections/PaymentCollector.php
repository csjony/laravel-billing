<?php

namespace App\Billing\Collections;

use App\Billing\ProviderUnavailable;
use App\Models\Invoice;
use App\Models\PaymentAttempt;

/** Charges the card on file for an invoice. */
interface PaymentCollector
{
    /**
     * May be called again for the same attempt when the first call's answer was lost. It must
     * then return that first answer, and never charge a second time.
     *
     * @throws ProviderUnavailable when it isn't known whether the card was charged
     */
    public function charge(Invoice $invoice, PaymentAttempt $attempt): ChargeResult;
}
