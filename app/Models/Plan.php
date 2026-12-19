<?php

namespace App\Models;

use App\Billing\Enums\PlanInterval;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['code', 'name', 'price_cents', 'currency', 'interval', 'active'])]
class Plan extends Model
{
    use HasFactory;

    protected function casts(): array
    {
        return [
            'price_cents' => 'integer',
            'interval' => PlanInterval::class,
            'active' => 'boolean',
        ];
    }
}
