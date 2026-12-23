<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CustomerResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'country' => $this->country,
            'card' => $this->card_last4 ? ['brand' => $this->card_brand, 'last4' => $this->card_last4] : null,
            'created_at' => $this->created_at,
            'subscription' => new SubscriptionResource($this->whenLoaded('currentSubscription')),
            'subscriptions' => SubscriptionResource::collection($this->whenLoaded('subscriptions')),
        ];
    }
}
