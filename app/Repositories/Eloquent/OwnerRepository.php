<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\Owner;
use App\Repositories\Contracts\OwnerRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;

class OwnerRepository implements OwnerRepositoryInterface
{
    public function getPaginated(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $query = Owner::with(['rooms']);

        if (isset($filters['is_active']) && $filters['is_active'] !== '') {
            $query->where('is_active', (bool) $filters['is_active']);
        }

        if (!empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('npwp', 'like', "%{$search}%")
                    ->orWhere('address', 'like', "%{$search}%")
                    ->orWhere('bank_name', 'like', "%{$search}%");
            });
        }

        return $query->orderBy('name', 'asc')->paginate($perPage);
    }

    public function getAll(array $filters = []): Collection
    {
        $query = Owner::with(['rooms']);

        if (isset($filters['is_active']) && $filters['is_active'] !== '') {
            $query->where('is_active', (bool) $filters['is_active']);
        }

        if (!empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        return $query->orderBy('name', 'asc')->get();
    }

    public function findById(string $id): ?Owner
    {
        return Owner::with(['rooms'])->find($id);
    }

    public function create(array $data): Owner
    {
        return Owner::create($data);
    }

    public function update(Owner $owner, array $data): Owner
    {
        $owner->update($data);
        return $owner->fresh(['rooms']);
    }

    public function delete(Owner $owner): bool
    {
        return (bool) $owner->delete();
    }
}

