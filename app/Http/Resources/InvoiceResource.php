<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class InvoiceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'customer_id' => $this->customer_id,
            'customer' => $this->whenLoaded('customer', fn () => ['id' => $this->customer->id, 'name' => $this->customer->name, 'email' => $this->customer->email]),
            'subscription_id' => $this->subscription_id,
            'reason' => $this->reason,
            'status' => $this->status,
            'currency' => $this->currency,
            'subtotal_cents' => $this->subtotal_cents,
            'discount_cents' => $this->discount_cents,
            'tax_cents' => $this->tax_cents,
            'total_cents' => $this->total_cents,
            'amount_refunded_cents' => $this->amount_refunded_cents,
            'attempt_count' => $this->attempt_count,
            'next_attempt_at' => $this->next_attempt_at,
            'period_start' => $this->period_start,
            'period_end' => $this->period_end,
            'due_at' => $this->due_at,
            'paid_at' => $this->paid_at,
            'created_at' => $this->created_at,
            'lines' => $this->whenLoaded('lines', fn () => $this->lines->map(fn ($line) => [
                'description' => $line->description,
                'amount_cents' => $line->amount_cents,
            ])),
            'attempts' => $this->whenLoaded('attempts', fn () => $this->attempts->sortBy('id')->values()->map(fn ($a) => [
                'status' => $a->status, 'failure_code' => $a->failure_code, 'source' => $a->source,
                'amount_cents' => $a->amount_cents, 'attempted_at' => $a->attempted_at,
            ])),
            'credit_notes' => $this->whenLoaded('creditNotes', fn () => $this->creditNotes->map(fn ($n) => [
                'number' => $n->number, 'status' => $n->status, 'amount_cents' => $n->amount_cents, 'reason' => $n->reason, 'memo' => $n->memo, 'created_at' => $n->created_at,
            ])),
        ];
    }
}
