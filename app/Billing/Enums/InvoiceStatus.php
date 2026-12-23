<?php

namespace App\Billing\Enums;

enum InvoiceStatus: string
{
    case Open = 'open';
    case Paid = 'paid';
    case Void = 'void';
    // Given up on after the last payment retry.
    case Uncollectible = 'uncollectible';
}
