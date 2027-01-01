<?php

namespace App\Billing\Payments;

use App\Models\Customer;
use App\Models\Invoice;

/** What billing asks of a payment provider, besides charging a saved card. */
interface PaymentGateway
{
    /** Asks the provider to collect the invoice total on the customer's page. Retrying for the same invoice is safe. */
    public function createPaymentIntent(Invoice $invoice): PaymentIntent;

    public function retrievePaymentIntent(string $id): PaymentIntent;

    /** Starts saving a card. The client secret goes to the browser; no card data comes here. */
    public function createSetupIntent(Customer $customer): PaymentIntent;

    /** The card a finished SetupIntent saved. Throws if it isn't finished or is another customer's. */
    public function savedCard(Customer $customer, string $setupIntentId): SavedCard;

    /**
     * Returns money for a payment. The same key never refunds twice.
     *
     * @return string the provider's refund id
     */
    public function refund(string $paymentRef, int $amountCents, string $idempotencyKey): string;
}
