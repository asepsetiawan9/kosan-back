<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\Property;
use App\Repositories\Contracts\PropertyRepositoryInterface;
use App\Support\DoorSearch;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;

class PropertyRepository implements PropertyRepositoryInterface
{
    public function getAll(array $filters = []): Collection
    {
        $query = Property::with(['manager', 'rooms']);
        $this->applyFilters($query, $filters);

        return $query->orderBy('name', 'asc')->get();
    }

    public function getPaginated(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $query = Property::with(['manager', 'rooms']);
        $this->applyFilters($query, $filters);

        return $query->orderBy('created_at', 'desc')->paginate($perPage);
    }

    private function applyFilters($query, array $filters): void
    {
        if (!empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('address', 'like', "%{$search}%")
                    ->orWhere('city', 'like', "%{$search}%")
                    ->orWhere('owner_name', 'like', "%{$search}%")
                    ->orWhereHas('rooms', fn ($rq) => DoorSearch::applyRoomConstraint($rq, $search));
            });
        }

        if (!empty($filters['city'])) {
            $query->where('city', $filters['city']);
        }
    }

    public function findById(string $id): ?Property
    {
        return Property::with(['manager', 'rooms.images', 'rooms.facilities'])->find($id);
    }

    public function create(array $data): Property
    {
        return Property::create($data);
    }

    public function update(Property $property, array $data): Property
    {
        $property->update($data);
        return $property->fresh(['manager', 'rooms']);
    }

    public function delete(Property $property): bool
    {
        return (bool) $property->delete();
    }
}
