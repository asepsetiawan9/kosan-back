<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Owner;
use App\Repositories\Contracts\OwnerRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

class OwnerService
{
    public function __construct(
        private readonly OwnerRepositoryInterface $ownerRepository
    ) {}

    public function getPaginatedOwners(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        return $this->ownerRepository->getPaginated($filters, $perPage);
    }

    public function getAllOwners(array $filters = []): Collection
    {
        return $this->ownerRepository->getAll($filters);
    }

    public function getOwnerById(string $id): Owner
    {
        $owner = $this->ownerRepository->findById($id);
        if (!$owner) {
            throw ValidationException::withMessages([
                'owner' => ['Data pemilik tidak ditemukan.'],
            ]);
        }
        return $owner;
    }

    public function createOwner(array $data): Owner
    {
        return $this->ownerRepository->create($data);
    }

    public function updateOwner(string $id, array $data): Owner
    {
        $owner = $this->getOwnerById($id);
        return $this->ownerRepository->update($owner, $data);
    }

    public function deleteOwner(string $id): bool
    {
        $owner = $this->getOwnerById($id);

        if ($owner->rooms()->count() > 0) {
            throw ValidationException::withMessages([
                'owner' => ['Tidak dapat menghapus pemilik yang masih memiliki kamar terdaftar. Lepas atau pindahkan kepemilikan kamar terlebih dahulu.'],
            ]);
        }

        return $this->ownerRepository->delete($owner);
    }
}

