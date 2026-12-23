<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SubscriptionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'customer_id' => $this->customer_id,
            'status' => $this->status,
            'plan' => new PlanResource($this->whenLoaded('plan')),
            'pending_plan' => new PlanResource($this->whenLoaded('pendingPlan')),
            'quantity' => $this->quantity,
            'pending_quantity' => $this->pending_quantity,
            'mrr_cents' => $this->mrr_cents,
            'coupon' => new CouponResource($this->whenLoaded('coupon')),
            'discount_ends_at' => $this->discount_ends_at,
            'trial_ends_at' => $this->trial_ends_at,
            'current_period_start' => $this->current_period_start,
            'current_period_end' => $this->current_period_end,
            'cancel_at_period_end' => $this->cancel_at_period_end,
            'cancel_reason' => $this->cancel_reason,
            'canceled_at' => $this->canceled_at,
            'created_at' => $this->created_at,
        ];
    }
}
