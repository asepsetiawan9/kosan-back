<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreTenancyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'room_id' => ['required', 'uuid', 'exists:rooms,id'],
            'tenant_name' => ['required', 'string', 'max:255'],
            'tenant_phone' => ['required', 'string', 'max:20'],
            'tenant_email' => ['nullable', 'email', 'max:255'],
            'tenant_nik' => ['nullable', 'string', 'max:30'],
            'tenant_birth_date' => ['nullable', 'date'],
            'tenant_address' => ['nullable', 'string', 'max:1000'],
            'tenant_occupation' => ['nullable', 'string', 'max:100'],
            'tenant_workplace' => ['nullable', 'string', 'max:255'],
            'document_type' => ['nullable', 'in:ktp,kk,sim,lainnya'],
            'document' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'start_date' => ['required', 'date'],
            'end_date' => ['nullable', 'date', 'after:start_date'],
            'billing_due_day' => ['required', 'integer', 'min:1', 'max:31'],
            'monthly_rent' => ['nullable', 'numeric', 'min:0'],
            'deposit_amount' => ['nullable', 'numeric', 'min:0'],
            'create_first_invoice' => ['nullable', 'boolean'],
        ];
    }
}
