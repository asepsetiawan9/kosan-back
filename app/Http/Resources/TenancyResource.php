<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\URL;

class TenancyResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'room_id' => $this->room_id,
            'user_id' => $this->user_id,
            'tenant_name' => $this->tenant_name,
            'tenant_phone' => $this->tenant_phone,
            'tenant_email' => $this->tenant_email,
            'tenant_nik' => $this->tenant_nik,
            'tenant_birth_date' => $this->tenant_birth_date?->format('Y-m-d'),
            'tenant_address' => $this->tenant_address,
            'tenant_occupation' => $this->tenant_occupation,
            'tenant_workplace' => $this->tenant_workplace,
            'document_type' => $this->document_type,
            'document_original_name' => $this->document_original_name,
            'document_url' => $this->document_path
                ? URL::temporarySignedRoute('admin.tenancies.document.stream', now()->addMinutes(15), ['id' => $this->id])
                : null,
            'start_date' => $this->start_date?->format('Y-m-d'),
            'end_date' => $this->end_date?->format('Y-m-d'),
            'billing_due_day' => $this->billing_due_day,
            'monthly_rent' => $this->monthly_rent !== null ? (float) $this->monthly_rent : null,
            'effective_monthly_rent' => $this->effective_monthly_rent,
            'deposit_amount' => (float) $this->deposit_amount,
            'deposit_status' => $this->deposit_status,
            'status' => $this->status,
            'deposit_deduction' => $this->deposit_deduction !== null ? (float) $this->deposit_deduction : null,
            'deduction_reason' => $this->deduction_reason,
            'checkout_date' => $this->checkout_date?->format('Y-m-d'),
            'room' => new RoomResource($this->whenLoaded('room')),
            'invoices' => InvoiceResource::collection($this->whenLoaded('invoices')),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
