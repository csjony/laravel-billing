<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['invoice_id', 'amount_cents', 'status', 'failure_code', 'source', 'attempted_at'])]
class PaymentAttempt extends Model
{
    protected function casts(): array
    {
        return ['amount_cents' => 'integer', 'attempted_at' => 'immutable_datetime'];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
