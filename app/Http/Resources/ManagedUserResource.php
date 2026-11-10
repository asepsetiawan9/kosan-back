<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Representasi akun untuk menu Manajemen User (admin only).
 * Tidak pernah mengekspos password / remember_token.
 */
class ManagedUserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'role' => $this->role,
            'is_active' => (bool) ($this->is_active ?? true),
            'must_change_password' => (bool) $this->must_change_password,
            'active_tenancies_count' => (int) ($this->active_tenancies_count ?? 0),
            'is_self' => $request->user()?->id === $this->id,
            'last_login_at' => $this->last_login_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}

