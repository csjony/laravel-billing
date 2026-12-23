<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EventResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'subscription_id' => $this->subscription_id,
            'customer' => $this->whenLoaded('customer', fn () => ['id' => $this->customer->id, 'name' => $this->customer->name]),
            'mrr_before_cents' => $this->mrr_before_cents,
            'mrr_after_cents' => $this->mrr_after_cents,
            'mrr_delta_cents' => $this->mrr_delta_cents,
            'detail' => (object) ($this->detail ?? []),
            'occurred_at' => $this->occurred_at,
        ];
    }
}
