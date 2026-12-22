<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\Room;
use App\Models\RoomImage;
use App\Repositories\Contracts\RoomRepositoryInterface;
use App\Support\DoorSearch;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class RoomRepository implements RoomRepositoryInterface
{
    public function getPaginated(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $query = Room::with(['images', 'facilities', 'activeTenancy', 'property', 'owner']);
        $this->applyFilters($query, $filters, includeStatus: true);

        return $query->orderBy('room_number', 'asc')->paginate($perPage);
    }

    public function getSummary(array $filters = []): array
    {
        $query = Room::query();
        $this->applyFilters($query, $filters, includeStatus: false);

        $counts = $query->select('status', DB::raw('COUNT(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status');

        $typeQuery = Room::query();
        $this->applyFilters($typeQuery, $filters, includeStatus: false);
        $typeCounts = $typeQuery->select('type', DB::raw('COUNT(*) as total'))
            ->groupBy('type')
            ->pluck('total', 'type');

        $kosong = (int) ($counts['kosong'] ?? 0);
        $dipesan = (int) ($counts['dipesan'] ?? 0);
        $terisi = (int) ($counts['terisi'] ?? 0);
        $maintenance = (int) ($counts['maintenance'] ?? 0);

        return [
            'total' => $kosong + $dipesan + $terisi + $maintenance,
            'kosong' => $kosong,
            'dipesan' => $dipesan,
            'terisi' => $terisi,
            'maintenance' => $maintenance,
            'by_type' => [
                'standar' => (int) ($typeCounts['standar'] ?? 0),
                'deluxe' => (int) ($typeCounts['deluxe'] ?? 0),
                'vip' => (int) ($typeCounts['vip'] ?? 0),
                'paviliun' => (int) ($typeCounts['paviliun'] ?? 0),
            ],
        ];
    }

    private function applyFilters($query, array $filters, bool $includeStatus = true): void
    {
        if (!empty($filters['property_id'])) {
            $query->where('property_id', $filters['property_id']);
        }

        if (!empty($filters['owner_id'])) {
            $query->where('owner_id', $filters['owner_id']);
        }

        if ($includeStatus && !empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (!empty($filters['type'])) {
            $query->where('type', $filters['type']);
        }

        if (!empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                DoorSearch::applyRoomConstraint(
                    $q,
                    $search,
                    includeProperty: true,
                    includeOwner: true,
                    includeDescription: true
                );

                $q->orWhereHas('activeTenancy', function ($tq) use ($search) {
                    $tq->where('tenant_name', 'like', "%{$search}%")
                        ->orWhere('tenant_phone', 'like', "%{$search}%");
                });
            });
        }
    }

    public function allAvailable(): Collection
    {
        return Room::with(['property', 'owner'])->where('status', 'kosong')->orderBy('room_number')->get();
    }

    public function findById(string $id): ?Room
    {
        return Room::with(['images', 'facilities', 'activeTenancy.invoices', 'property', 'owner'])->find($id);
    }

    public function create(array $data): Room
    {
        return Room::create($data);
    }

    public function update(Room $room, array $data): Room
    {
        $room->update($data);
        return $room->fresh(['images', 'facilities', 'property', 'owner', 'activeTenancy']);
    }

    public function delete(Room $room): bool
    {
        return (bool) $room->delete();
    }

    public function syncFacilities(Room $room, array $facilityIds): void
    {
        $room->facilities()->sync($facilityIds);
    }

    public function addImage(Room $room, string $imagePath, bool $isPrimary = false, int $order = 0): void
    {
        if ($isPrimary) {
            RoomImage::where('room_id', $room->id)->update(['is_primary' => false]);
        }

        RoomImage::create([
            'room_id' => $room->id,
            'image_path' => $imagePath,
            'is_primary' => $isPrimary,
            'order' => $order,
        ]);
    }

    public function removeImage(string $imageId): bool
    {
        $image = RoomImage::find($imageId);
        return $image ? (bool) $image->delete() : false;
    }
}
