<?php

namespace App\Billing\Collections;

use App\Models\Invoice;

/** Charges the card on file for an invoice. */
interface PaymentCollector
{
    public function charge(Invoice $invoice): ChargeResult;
}
