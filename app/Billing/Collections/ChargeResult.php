<?php

namespace App\Billing\Collections;

/** What the provider answered. $ref is its id for the payment. */
final class ChargeResult
{
    private function __construct(
        public readonly string $status,
        public readonly ?string $failureCode = null,
        public readonly ?string $ref = null,
    ) {}

    public static function succeeded(?string $ref = null): self
    {
        return new self('succeeded', ref: $ref);
    }

    /** The bank said no. */
    public static function failed(string $code, ?string $ref = null): self
    {
        return new self('failed', $code, $ref);
    }

    /** Accepted, but not settled yet: a webhook or a later check brings the answer. */
    public static function pending(?string $ref = null): self
    {
        return new self('processing', ref: $ref);
    }

    /** The card was never asked, e.g. a bad API key. Not the customer's fault, so it uses up no retry. */
    public static function notSent(string $code): self
    {
        return new self('not_sent', $code);
    }
}
