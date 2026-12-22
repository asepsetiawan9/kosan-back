<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class InvoiceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $due1 = $this->due_date?->format('Y-m-d');
        $due2 = $this->due_date_2?->format('Y-m-d') ?? ($this->due_date ? $this->due_date->copy()->addDays(3)->format('Y-m-d') : null);
        $due3 = $this->due_date_3?->format('Y-m-d') ?? ($this->due_date ? $this->due_date->copy()->addDays(7)->format('Y-m-d') : null);

        return [
            'id' => $this->id,
            'tenancy_id' => $this->tenancy_id,
            'invoice_number' => $this->invoice_number,
            'period' => $this->period,
            'total_amount' => (float) $this->total_amount,
            'paid_amount' => (float) $this->paid_amount,
            'remaining_amount' => (float) $this->remaining_amount,
            'status' => $this->status,
            'due_date' => $due1,
            'due_date_1' => $due1,
            'due_date_2' => $due2,
            'due_date_3' => $due3,
            'due_stage' => $this->due_stage,
            'tenancy' => new TenancyResource($this->whenLoaded('tenancy')),
            'items' => $this->whenLoaded('items', function () {
                return $this->items->map(function ($item) {
                    return [
                        'id' => $item->id,
                        'description' => $item->description,
                        'amount' => (float) $item->amount,
                        'item_type' => $item->item_type,
                    ];
                });
            }),
            'active_promise' => $this->whenLoaded('activePromise', function () {
                return $this->activePromise ? [
                    'id' => $this->activePromise->id,
                    'promised_date' => $this->activePromise->promised_date?->format('Y-m-d'),
                    'promised_amount' => (float) $this->activePromise->promised_amount,
                    'notes' => $this->activePromise->notes,
                    'status' => $this->activePromise->status,
                ] : null;
            }),
            'payment_promises' => $this->whenLoaded('paymentPromises', function () {
                return $this->paymentPromises->map(function ($p) {
                    return [
                        'id' => $p->id,
                        'promised_date' => $p->promised_date?->format('Y-m-d'),
                        'promised_amount' => (float) $p->promised_amount,
                        'notes' => $p->notes,
                        'status' => $p->status,
                        'created_at' => $p->created_at?->toIso8601String(),
                    ];
                });
            }),
            'payments' => PaymentResource::collection($this->whenLoaded('payments')),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
