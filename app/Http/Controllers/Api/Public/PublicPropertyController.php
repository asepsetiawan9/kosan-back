<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Public;

use App\Http\Controllers\Controller;
use App\Http\Resources\PublicPropertyResource;
use App\Models\Property;
use App\Support\DoorSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class PublicPropertyController extends Controller
{
    /**
     * List properti kosan untuk iklan & katalog publik.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = Property::with([
            'featuredMedia',
            'media',
            'rooms' => function ($q) {
                $q->publiclyVisible()
                    ->with(['facilities', 'primaryImage', 'images']);
            },
        ])->withCount([
            'rooms as all_rooms_count',
            'rooms as available_rooms_count' => fn ($q) => $q->where('status', 'kosong'),
        ]);

        if ($request->filled('search')) {
            $rawSearch = trim((string) $request->query('search'));
            $search = '%' . $rawSearch . '%';
            $query->where(function ($q) use ($search, $rawSearch) {
                $q->where('name', 'like', $search)
                    ->orWhere('address', 'like', $search)
                    ->orWhere('city', 'like', $search)
                    ->orWhereHas('rooms', function ($rq) use ($rawSearch) {
                        $rq->publiclyVisible();
                        DoorSearch::applyRoomConstraint($rq, $rawSearch);
                    });
            });
        }

        if ($request->filled('city')) {
            $query->where('city', $request->query('city'));
        }

        $query->orderBy('name', 'asc');

        if ($request->boolean('all')) {
            return PublicPropertyResource::collection($query->get());
        }

        $perPage = min(max((int) $request->query('per_page', 12), 1), 200);
        $properties = $query->paginate($perPage);

        return PublicPropertyResource::collection($properties);
    }

    /**
     * Detail properti + kamar tersedia + media video & foto + lokasi maps.
     */
    public function show(string $id): PublicPropertyResource|JsonResponse
    {
        $property = Property::with([
            'featuredMedia',
            'media',
            'rooms' => function ($q) {
                $q->publiclyVisible()
                    ->with(['facilities', 'primaryImage', 'images']);
            },
        ])->withCount([
            'rooms as all_rooms_count',
            'rooms as available_rooms_count' => fn ($q) => $q->where('status', 'kosong'),
        ])->find($id);

        if (!$property) {
            return response()->json([
                'message' => 'Properti tidak ditemukan.',
            ], 404);
        }

        return new PublicPropertyResource($property);
    }
}
