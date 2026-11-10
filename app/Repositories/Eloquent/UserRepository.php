<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\User;
use App\Repositories\Contracts\UserRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

class UserRepository implements UserRepositoryInterface
{
    private const MAX_PER_PAGE = 100;

    public function getPaginated(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $perPage = max(1, min($perPage, self::MAX_PER_PAGE));

        $query = User::query()
            ->withCount(['tenancies as active_tenancies_count' => fn (Builder $q) => $q->where('status', 'aktif')]);

        $this->applyFilters($query, $filters);

        return $query
            ->orderByRaw("CASE WHEN role = 'admin' THEN 0 ELSE 1 END")
            ->orderBy('name')
            ->paginate($perPage)
            ->withQueryString();
    }

    public function findById(string $id): ?User
    {
        return User::query()
            ->withCount(['tenancies as active_tenancies_count' => fn (Builder $q) => $q->where('status', 'aktif')])
            ->find($id);
    }

    public function create(array $data): User
    {
        return User::query()->create($data);
    }

    public function update(User $user, array $data): User
    {
        $user->fill($data)->save();

        return $this->findById($user->id) ?? $user;
    }

    public function delete(User $user): bool
    {
        return (bool) $user->delete();
    }

    public function countActiveAdmins(?string $excludeUserId = null): int
    {
        return User::query()
            ->where('role', User::ROLE_ADMIN)
            ->where('is_active', true)
            ->when($excludeUserId, fn (Builder $q) => $q->whereKeyNot($excludeUserId))
            ->count();
    }

    public function hasActiveTenancy(User $user): bool
    {
        return $user->tenancies()->where('status', 'aktif')->exists();
    }

    public function revokeAllTokens(User $user): void
    {
        $user->tokens()->delete();
    }

    public function getSummary(): array
    {
        $row = User::query()
            ->selectRaw('COUNT(*) as total')
            ->selectRaw("SUM(CASE WHEN role = 'admin' THEN 1 ELSE 0 END) as admins")
            ->selectRaw("SUM(CASE WHEN role = 'penyewa' THEN 1 ELSE 0 END) as tenants")
            ->selectRaw('SUM(CASE WHEN is_active = ? THEN 1 ELSE 0 END) as inactive', [false])
            ->first();

        return [
            'total' => (int) ($row->total ?? 0),
            'admins' => (int) ($row->admins ?? 0),
            'tenants' => (int) ($row->tenants ?? 0),
            'inactive' => (int) ($row->inactive ?? 0),
        ];
    }

    private function applyFilters(Builder $query, array $filters): void
    {
        $role = $filters['role'] ?? null;
        if (is_string($role) && in_array($role, User::ROLES, true)) {
            $query->where('role', $role);
        }

        $isActive = $filters['is_active'] ?? null;
        if ($isActive !== null && $isActive !== '') {
            $query->where('is_active', filter_var($isActive, FILTER_VALIDATE_BOOLEAN));
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search === '') {
            return;
        }

        $like = '%' . addcslashes($search, '%_\\') . '%';
        $query->where(function (Builder $q) use ($like) {
            $q->where('name', 'like', $like)
                ->orWhere('email', 'like', $like)
                ->orWhere('phone', 'like', $like);
        });
    }
}
