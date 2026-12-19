<?php

namespace App\Models;

use App\Billing\Enums\InvoiceStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'customer_id', 'subscription_id', 'number', 'reason', 'status', 'currency', 'subtotal_cents',
    'tax_cents', 'total_cents', 'period_start', 'period_end', 'due_at', 'paid_at', 'stripe_payment_intent_id',
])]
class Invoice extends Model
{
    public const REASON_SUBSCRIBE = 'subscription_create';

    public const REASON_RENEWAL = 'subscription_cycle';

    public const REASON_UPGRADE = 'subscription_update';

    protected function casts(): array
    {
        return [
            'status' => InvoiceStatus::class,
            'subtotal_cents' => 'integer',
            'tax_cents' => 'integer',
            'total_cents' => 'integer',
            'period_start' => 'immutable_datetime',
            'period_end' => 'immutable_datetime',
            'due_at' => 'immutable_datetime',
            'paid_at' => 'immutable_datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class);
    }
}
