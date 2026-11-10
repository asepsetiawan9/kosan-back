<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class UpdateUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && $this->user()->isAdmin();
    }

    protected function prepareForValidation(): void
    {
        $merge = [];
        if (is_string($this->email)) {
            $merge['email'] = strtolower(trim($this->email));
        }
        if (is_string($this->name)) {
            $merge['name'] = trim($this->name);
        }
        $this->merge($merge);
    }

    public function rules(): array
    {
        $userId = (string) $this->route('id');

        return [
            'name' => ['sometimes', 'required', 'string', 'min:2', 'max:100'],
            'email' => ['sometimes', 'required', 'email:rfc', 'max:150', Rule::unique('users', 'email')->ignore($userId)],
            'phone' => ['sometimes', 'nullable', 'string', 'max:20', 'regex:/^[0-9+\-\s]{8,20}$/', Rule::unique('users', 'phone')->ignore($userId)],
            'role' => ['sometimes', 'required', Rule::in(User::ROLES)],
            // Kosong = password tidak diubah.
            'password' => ['nullable', 'confirmed', Password::min(8)->letters()->numbers()],
            'is_active' => ['sometimes', 'boolean'],
            'must_change_password' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'email.unique' => 'Email sudah digunakan oleh akun lain.',
            'phone.unique' => 'Nomor HP sudah digunakan oleh akun lain.',
            'phone.regex' => 'Format nomor HP tidak valid.',
            'password.confirmed' => 'Konfirmasi kata sandi tidak cocok.',
            'role.in' => 'Peran pengguna harus admin atau penyewa.',
        ];
    }
}

