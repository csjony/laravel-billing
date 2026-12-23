<?php

namespace App\Models;

use App\Billing\Enums\PlanInterval;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['code', 'name', 'price_cents', 'currency', 'interval', 'active', 'description', 'per_seat', 'trial_days', 'tier'])]
class Plan extends Model
{
    use HasFactory;

    protected function casts(): array
    {
        return [
            'price_cents' => 'integer',
            'interval' => PlanInterval::class,
            'active' => 'boolean',
            'per_seat' => 'boolean',
            'trial_days' => 'integer',
            'tier' => 'integer',
        ];
    }

    /** The plan's price per month, so monthly and yearly plans compare. */
    public function monthlyCents(int $quantity = 1): int
    {
        $price = $this->price_cents * ($this->per_seat ? max(1, $quantity) : 1);

        return $this->interval === PlanInterval::Year ? intdiv($price + 6, 12) : $price;
    }
}
