<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CouponResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'label' => $this->label(),
            'percent_off' => $this->percent_off,
            'amount_off_cents' => $this->amount_off_cents,
            'duration' => $this->duration,
            'duration_months' => $this->duration_months,
            'max_redemptions' => $this->max_redemptions,
            'times_redeemed' => $this->times_redeemed,
            'active' => $this->active,
        ];
    }
}
