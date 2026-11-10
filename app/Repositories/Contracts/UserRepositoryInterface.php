<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface UserRepositoryInterface
{
    /**
     * @param array{search?: string|null, role?: string|null, is_active?: string|bool|null} $filters
     */
    public function getPaginated(array $filters = [], int $perPage = 15): LengthAwarePaginator;

    public function findById(string $id): ?User;

    public function create(array $data): User;

    public function update(User $user, array $data): User;

    public function delete(User $user): bool;

    public function countActiveAdmins(?string $excludeUserId = null): int;

    public function hasActiveTenancy(User $user): bool;

    public function revokeAllTokens(User $user): void;

    /**
     * @return array{total: int, admins: int, tenants: int, inactive: int}
     */
    public function getSummary(): array;
}

