<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\Owner;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;

interface OwnerRepositoryInterface
{
    public function getPaginated(array $filters = [], int $perPage = 15): LengthAwarePaginator;
    public function getAll(array $filters = []): Collection;
    public function findById(string $id): ?Owner;
    public function create(array $data): Owner;
    public function update(Owner $owner, array $data): Owner;
    public function delete(Owner $owner): bool;
}

