<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreOwnerRequest;
use App\Http\Requests\UpdateOwnerRequest;
use App\Http\Resources\OwnerResource;
use App\Services\OwnerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class OwnerController extends Controller
{
    public function __construct(
        private readonly OwnerService $ownerService
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->only(['search', 'is_active']);

        if ($request->boolean('all')) {
            $owners = $this->ownerService->getAllOwners($filters);
            return OwnerResource::collection($owners);
        }

        $perPage = (int) $request->get('per_page', 15);
        $owners = $this->ownerService->getPaginatedOwners($filters, $perPage);

        return OwnerResource::collection($owners);
    }

    public function store(StoreOwnerRequest $request): JsonResponse
    {
        $owner = $this->ownerService->createOwner($request->validated());

        return response()->json([
            'message' => 'Data pemilik berhasil ditambahkan.',
            'data' => new OwnerResource($owner),
        ], 201);
    }

    public function show(string $id): JsonResponse
    {
        $owner = $this->ownerService->getOwnerById($id);

        return response()->json([
            'data' => new OwnerResource($owner),
        ]);
    }

    public function update(UpdateOwnerRequest $request, string $id): JsonResponse
    {
        $owner = $this->ownerService->updateOwner($id, $request->validated());

        return response()->json([
            'message' => 'Data pemilik berhasil diperbarui.',
            'data' => new OwnerResource($owner),
        ]);
    }

    public function destroy(string $id): JsonResponse
    {
        $this->ownerService->deleteOwner($id);

        return response()->json([
            'message' => 'Data pemilik berhasil dihapus.',
        ]);
    }
}

