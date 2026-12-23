<?php

namespace App\Billing\Collections;

final class ChargeResult
{
    private function __construct(public readonly bool $ok, public readonly ?string $failureCode) {}

    public static function succeeded(): self
    {
        return new self(true, null);
    }

    public static function failed(string $code): self
    {
        return new self(false, $code);
    }
}
