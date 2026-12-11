<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreRoomRequest;
use App\Http\Requests\UpdateRoomRequest;
use App\Http\Resources\RoomResource;
use App\Services\RoomService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class RoomController extends Controller
{
    public function __construct(
        private readonly RoomService $roomService
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->only(['property_id', 'owner_id', 'status', 'type', 'search']);
        $perPage = $request->boolean('all')
            ? max(\App\Models\Room::count(), 1)
            : max(1, (int) $request->get('per_page', 15));
        $rooms = $this->roomService->getPaginatedRooms($filters, $perPage);
        $summary = $this->roomService->getRoomSummary($filters);

        return RoomResource::collection($rooms)->additional([
            'summary' => $summary,
        ]);
    }

    public function available(): AnonymousResourceCollection
    {
        $rooms = $this->roomService->getAvailableRooms();
        return RoomResource::collection($rooms);
    }

    public function store(StoreRoomRequest $request): JsonResponse
    {
        $data = $request->safe()->only(['property_id', 'owner_id', 'room_number', 'name', 'type', 'base_price', 'description']);
        $facilityIds = $request->validated('facility_ids', []);
        $images = $request->validated('images', []);

        $uploadedFile = $request->file('image') ?? $request->file('photo');
        if ($uploadedFile) {
            $images[] = [
                'file' => $uploadedFile,
                'is_primary' => true,
                'order' => 0,
            ];
        }

        $room = $this->roomService->createRoom($data, $facilityIds, $images);

        return response()->json([
            'message' => 'Kamar berhasil dibuat.',
            'data' => new RoomResource($room),
        ], 201);
    }

    public function show(string $id): JsonResponse
    {
        $room = $this->roomService->getRoomById($id);

        return response()->json([
            'data' => new RoomResource($room),
        ]);
    }

    public function update(UpdateRoomRequest $request, string $id): JsonResponse
    {
        $data = $request->safe()->only(['property_id', 'owner_id', 'room_number', 'name', 'type', 'base_price', 'description', 'status']);
        $facilityIds = $request->has('facility_ids') ? $request->validated('facility_ids') : null;

        $room = $this->roomService->updateRoom($id, $data, $facilityIds);

        $uploadedFile = $request->file('image') ?? $request->file('photo');
        if ($uploadedFile) {
            $this->roomService->addRoomImage($id, $uploadedFile, isPrimary: true);
            $room->load('images');
        }

        return response()->json([
            'message' => 'Data kamar berhasil diperbarui.',
            'data' => new RoomResource($room),
        ]);
    }

    public function uploadImage(Request $request, string $id): JsonResponse
    {
        $request->validate([
            'image' => ['nullable', 'file', 'image', 'mimes:jpeg,png,jpg,webp', 'max:5120'],
            'photo' => ['nullable', 'file', 'image', 'mimes:jpeg,png,jpg,webp', 'max:5120'],
            'file' => ['nullable', 'file', 'image', 'mimes:jpeg,png,jpg,webp', 'max:5120'],
        ]);

        $file = $request->file('image') ?? $request->file('photo') ?? $request->file('file');
        if (!$file) {
            return response()->json(['message' => 'Tidak ada berkas foto yang diunggah.'], 422);
        }

        $this->roomService->addRoomImage($id, $file, isPrimary: true);
        $room = $this->roomService->getRoomById($id);

        return response()->json([
            'message' => 'Foto kamar berhasil diunggah.',
            'data' => new RoomResource($room),
        ]);
    }

    public function destroy(string $id): JsonResponse
    {
        $this->roomService->deleteRoom($id);

        return response()->json([
            'message' => 'Kamar berhasil dihapus.',
        ]);
    }
}
