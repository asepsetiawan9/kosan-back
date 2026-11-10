<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreUserRequest;
use App\Http\Requests\Admin\UpdateUserRequest;
use App\Http\Resources\ManagedUserResource;
use App\Services\UserManagementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class UserManagementController extends Controller
{
    public function __construct(
        private readonly UserManagementService $userManagementService
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->only(['search', 'role', 'is_active']);
        $perPage = (int) $request->query('per_page', 15);

        return ManagedUserResource::collection(
            $this->userManagementService->getPaginatedUsers($filters, $perPage)
        )->additional([
            'summary' => $this->userManagementService->getSummary(),
        ]);
    }

    public function store(StoreUserRequest $request): JsonResponse
    {
        $user = $this->userManagementService->createUser($request->validated());

        return response()->json([
            'message' => 'Akun pengguna berhasil dibuat.',
            'data' => new ManagedUserResource($user),
        ], 201);
    }

    public function show(string $id): JsonResponse
    {
        return response()->json([
            'data' => new ManagedUserResource($this->userManagementService->getUserById($id)),
        ]);
    }

    public function update(UpdateUserRequest $request, string $id): JsonResponse
    {
        $user = $this->userManagementService->updateUser($id, $request->validated(), $request->user());

        return response()->json([
            'message' => 'Akun pengguna berhasil diperbarui.',
            'data' => new ManagedUserResource($user),
        ]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $this->userManagementService->deleteUser($id, $request->user());

        return response()->json([
            'message' => 'Akun pengguna berhasil dihapus.',
        ]);
    }
}

