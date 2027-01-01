<?php

namespace App\Billing\Collections;

use App\Models\Invoice;
use App\Models\PaymentAttempt;

/**
 * A made-up card network for the demo and the tests, so failed payments and retries can be
 * shown without a payment provider. The outcome depends only on the card's last four digits,
 * like Stripe's test cards:
 *   0002  always declined
 *   9995  insufficient funds on the first two tries, then paid
 *   0069  expired card
 *   none  no card on file
 *   other paid
 */
final class SimulatedCards implements PaymentCollector
{
    public function charge(Invoice $invoice, PaymentAttempt $attempt): ChargeResult
    {
        $card = $invoice->customer->card_last4;

        return match (true) {
            $card === null => ChargeResult::failed('no_card'),
            $card === '0002' => ChargeResult::failed('card_declined'),
            $card === '0069' => ChargeResult::failed('expired_card'),
            $card === '9995' && $invoice->attempt_count < 2 => ChargeResult::failed('insufficient_funds'),
            default => ChargeResult::succeeded(),
        };
    }
}
