<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['description', 'amount_cents'])]
class InvoiceLine extends Model
{
    protected function casts(): array
    {
        return ['amount_cents' => 'integer'];
    }
}
