<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['code', 'name', 'percent_off', 'amount_off_cents', 'duration', 'duration_months', 'max_redemptions', 'times_redeemed', 'active'])]
class Coupon extends Model
{
    public const ONCE = 'once';

    public const REPEATING = 'repeating';

    public const FOREVER = 'forever';

    protected function casts(): array
    {
        return [
            'percent_off' => 'integer',
            'amount_off_cents' => 'integer',
            'duration_months' => 'integer',
            'max_redemptions' => 'integer',
            'times_redeemed' => 'integer',
            'active' => 'boolean',
        ];
    }

    /** The discount on an amount, never more than the amount itself. */
    public function discountOn(int $amountCents): int
    {
        $off = $this->percent_off !== null
            ? intdiv($amountCents * $this->percent_off + 50, 100)
            : (int) $this->amount_off_cents;

        return min($amountCents, max(0, $off));
    }

    /** When a discount that starts at $from stops; null while it lasts forever. */
    public function endsAt(CarbonImmutable $from): ?CarbonImmutable
    {
        return match ($this->duration) {
            self::ONCE => $from->addSecond(),
            self::REPEATING => $from->addMonthsNoOverflow((int) $this->duration_months),
            default => null,
        };
    }

    public function label(): string
    {
        $off = $this->percent_off !== null ? "{$this->percent_off}% off" : sprintf('$%.2f off', $this->amount_off_cents / 100);

        return match ($this->duration) {
            self::ONCE => "$off the first invoice",
            self::REPEATING => "$off for {$this->duration_months} months",
            default => "$off forever",
        };
    }
}
