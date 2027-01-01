<?php

namespace App\Models;

use App\Billing\Enums\SubscriptionStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'customer_id', 'plan_id', 'pending_plan_id', 'status', 'billing_anchor', 'current_period_start',
    'current_period_end', 'cancel_at_period_end', 'canceled_at', 'quantity', 'pending_quantity', 'trial_ends_at',
    'coupon_id', 'discount_starts_at', 'discount_ends_at', 'mrr_cents', 'cancel_reason',
])]
class Subscription extends Model
{
    use HasFactory;

    protected function casts(): array
    {
        return [
            'status' => SubscriptionStatus::class,
            'billing_anchor' => 'immutable_datetime',
            'current_period_start' => 'immutable_datetime',
            'current_period_end' => 'immutable_datetime',
            'cancel_at_period_end' => 'boolean',
            'canceled_at' => 'immutable_datetime',
            'trial_ends_at' => 'immutable_datetime',
            'discount_starts_at' => 'immutable_datetime',
            'discount_ends_at' => 'immutable_datetime',
            'quantity' => 'integer',
            'pending_quantity' => 'integer',
            'mrr_cents' => 'integer',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function pendingPlan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'pending_plan_id');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(SubscriptionEvent::class);
    }
}
