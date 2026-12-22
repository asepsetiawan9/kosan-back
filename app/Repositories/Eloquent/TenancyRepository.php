<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\Tenancy;
use App\Repositories\Contracts\TenancyRepositoryInterface;
use App\Support\DoorSearch;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class TenancyRepository implements TenancyRepositoryInterface
{
    public function getPaginated(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $query = Tenancy::with(['room.property', 'room.owner', 'invoices', 'user']);
        $this->applyFilters($query, $filters, includeStatus: true);

        return $query->orderBy('created_at', 'desc')->paginate($perPage);
    }

    public function getSummary(array $filters = []): array
    {
        $query = Tenancy::query();
        $this->applyFilters($query, $filters, includeStatus: false);

        $counts = $query->select('status', DB::raw('COUNT(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status');

        $aktif = (int) ($counts['aktif'] ?? 0);
        $selesai = (int) ($counts['selesai'] ?? 0);
        $dibatalkan = (int) ($counts['dibatalkan'] ?? 0);

        return [
            'total' => $aktif + $selesai + $dibatalkan,
            'aktif' => $aktif,
            'selesai' => $selesai,
            'dibatalkan' => $dibatalkan,
        ];
    }

    private function applyFilters(Builder $query, array $filters, bool $includeStatus = true): void
    {
        if ($includeStatus && !empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (!empty($filters['room_id'])) {
            $query->where('room_id', $filters['room_id']);
        }

        if (!empty($filters['property_id'])) {
            $propertyId = $filters['property_id'];
            $query->whereHas('room', fn ($rq) => $rq->where('property_id', $propertyId));
        }

        if (!empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('tenant_name', 'like', "%{$search}%")
                    ->orWhere('tenant_phone', 'like', "%{$search}%")
                    ->orWhere('tenant_email', 'like', "%{$search}%")
                    ->orWhere('tenant_nik', 'like', "%{$search}%")
                    ->orWhereHas('room', fn ($rq) => DoorSearch::applyRoomConstraint($rq, $search, includeProperty: true));
            });
        }
    }

    public function findById(string $id): ?Tenancy
    {
        return Tenancy::with([
            'room.property',
            'room.owner',
            'invoices' => fn ($q) => $q->orderByDesc('period')->orderByDesc('created_at'),
            'invoices.items',
            'invoices.activePromise',
            'invoices.payments.verifier',
            'user',
        ])->find($id);
    }

    public function create(array $data): Tenancy
    {
        return Tenancy::create($data);
    }

    public function update(Tenancy $tenancy, array $data): Tenancy
    {
        $tenancy->update($data);
        return $tenancy->fresh(['room', 'invoices']);
    }

    public function delete(Tenancy $tenancy): bool
    {
        return (bool) $tenancy->delete();
    }

    public function hasActiveTenancy(string $roomId): bool
    {
        return Tenancy::where('room_id', $roomId)->where('status', 'aktif')->exists();
    }
}
