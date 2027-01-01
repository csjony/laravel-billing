<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['invoice_id', 'amount_cents', 'status', 'failure_code', 'source', 'attempted_at', 'idempotency_key', 'provider_ref'])]
class PaymentAttempt extends Model
{
    /** Sent, or about to be sent, to the provider; no answer yet. */
    public const PROCESSING = 'processing';

    public const SUCCEEDED = 'succeeded';

    public const FAILED = 'failed';

    /** The answer was lost for good; a person has to look it up at the provider. */
    public const UNKNOWN = 'unknown';

    protected function casts(): array
    {
        return ['amount_cents' => 'integer', 'attempted_at' => 'immutable_datetime'];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
