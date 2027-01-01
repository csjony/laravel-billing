<?php

namespace App\Billing\Payments;

final readonly class SavedCard
{
    public function __construct(
        public string $paymentMethodId,
        public string $brand,
        public string $last4,
    ) {}
}
