<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PaymentPromiseResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'invoice_id' => $this->invoice_id,
            'tenancy_id' => $this->tenancy_id,
            'promised_date' => $this->promised_date?->format('Y-m-d'),
            'promised_amount' => (float) $this->promised_amount,
            'notes' => $this->notes,
            'status' => $this->status,
            'invoice' => $this->whenLoaded('invoice', function () {
                return $this->invoice ? [
                    'id' => $this->invoice->id,
                    'invoice_number' => $this->invoice->invoice_number,
                    'period' => $this->invoice->period,
                    'total_amount' => (float) $this->invoice->total_amount,
                    'paid_amount' => (float) $this->invoice->paid_amount,
                    'status' => $this->invoice->status,
                    'due_date' => $this->invoice->due_date?->format('Y-m-d'),
                ] : null;
            }),
            'tenancy' => $this->whenLoaded('tenancy', function () {
                return $this->tenancy ? [
                    'id' => $this->tenancy->id,
                    'tenant_name' => $this->tenancy->tenant_name,
                    'tenant_phone' => $this->tenancy->tenant_phone,
                    'room' => $this->tenancy->room ? [
                        'id' => $this->tenancy->room->id,
                        'room_number' => $this->tenancy->room->room_number,
                        'name' => $this->tenancy->room->name,
                        'property' => $this->tenancy->room->relationLoaded('property') && $this->tenancy->room->property ? [
                            'id' => $this->tenancy->room->property->id,
                            'name' => $this->tenancy->room->property->name,
                        ] : null,
                    ] : null,
                ] : null;
            }),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}

