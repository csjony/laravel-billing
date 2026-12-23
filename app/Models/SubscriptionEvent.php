<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One change to a subscription, with what it did to monthly recurring revenue. */
#[Fillable(['subscription_id', 'customer_id', 'type', 'mrr_before_cents', 'mrr_after_cents', 'mrr_delta_cents', 'detail', 'occurred_at'])]
class SubscriptionEvent extends Model
{
    // Types that move MRR, used by the MRR movements report.
    public const NEW = 'new';

    public const UPGRADE = 'upgrade';

    public const DOWNGRADE = 'downgrade';

    public const SEATS_ADDED = 'seats_added';

    public const SEATS_REMOVED = 'seats_removed';

    public const DISCOUNT_ENDED = 'discount_ended';

    public const DISCOUNT_ADDED = 'discount_added';

    public const CHURN = 'churn';

    public const REACTIVATION = 'reactivation';

    // Types for the timeline only.
    public const TRIAL_STARTED = 'trial_started';

    public const TRIAL_EXPIRED = 'trial_expired';

    public const CANCEL_SCHEDULED = 'cancel_scheduled';

    public const CANCEL_UNDONE = 'cancel_undone';

    public const PAYMENT_FAILED = 'payment_failed';

    public const PAYMENT_RECOVERED = 'payment_recovered';

    public const REFUNDED = 'refunded';

    protected function casts(): array
    {
        return [
            'detail' => 'array',
            'occurred_at' => 'immutable_datetime',
            'mrr_before_cents' => 'integer',
            'mrr_after_cents' => 'integer',
            'mrr_delta_cents' => 'integer',
        ];
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
