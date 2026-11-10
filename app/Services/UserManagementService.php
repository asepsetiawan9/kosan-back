<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Repositories\Contracts\UserRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Business logic manajemen akun pengguna (admin & penyewa).
 * Seluruh guard integritas (admin terakhir, akun sendiri, sewa aktif) dipusatkan di sini.
 */
class UserManagementService
{
    public function __construct(
        private readonly UserRepositoryInterface $userRepository
    ) {}

    public function getPaginatedUsers(array $filters, int $perPage): LengthAwarePaginator
    {
        return $this->userRepository->getPaginated($filters, $perPage);
    }

    public function getSummary(): array
    {
        return $this->userRepository->getSummary();
    }

    public function getUserById(string $id): User
    {
        $user = $this->userRepository->findById($id);

        if (! $user) {
            throw ValidationException::withMessages([
                'user' => ['Data pengguna tidak ditemukan.'],
            ]);
        }

        return $user;
    }

    public function createUser(array $data): User
    {
        $payload = $this->normalizePayload($data);
        $payload['is_active'] = $payload['is_active'] ?? true;
        $payload['must_change_password'] = $payload['must_change_password'] ?? false;

        $user = $this->userRepository->create($payload);

        return $this->getUserById($user->id);
    }

    public function updateUser(string $id, array $data, User $actor): User
    {
        $user = $this->getUserById($id);
        $payload = $this->normalizePayload($data);

        $this->guardSelfModification($user, $payload, $actor);
        $this->guardLastAdmin($user, $payload);

        return DB::transaction(function () use ($user, $payload): User {
            $shouldRevokeTokens = $this->shouldRevokeTokens($user, $payload);
            $updated = $this->userRepository->update($user, $payload);

            if ($shouldRevokeTokens) {
                $this->userRepository->revokeAllTokens($updated);
            }

            return $updated;
        });
    }

    public function deleteUser(string $id, User $actor): void
    {
        $user = $this->getUserById($id);

        if ($user->id === $actor->id) {
            $this->fail('Anda tidak dapat menghapus akun yang sedang Anda gunakan.');
        }

        if ($user->isAdmin() && $user->is_active && $this->userRepository->countActiveAdmins($user->id) === 0) {
            $this->fail('Tidak dapat menghapus administrator aktif terakhir. Tambahkan admin lain terlebih dahulu.');
        }

        if ($this->userRepository->hasActiveTenancy($user)) {
            $this->fail('Pengguna ini masih memiliki sewa aktif. Lakukan checkout sewa terlebih dahulu sebelum menghapus akun.');
        }

        DB::transaction(function () use ($user): void {
            $this->userRepository->revokeAllTokens($user);
            $this->userRepository->delete($user);
        });
    }

    /**
     * Buang password kosong (artinya "tidak diubah") & field yang tidak dikenal.
     */
    private function normalizePayload(array $data): array
    {
        if (array_key_exists('password', $data) && ($data['password'] === null || $data['password'] === '')) {
            unset($data['password']);
        }

        unset($data['password_confirmation']);

        foreach (['phone'] as $nullableField) {
            if (array_key_exists($nullableField, $data) && trim((string) $data[$nullableField]) === '') {
                $data[$nullableField] = null;
            }
        }

        return $data;
    }

    private function guardSelfModification(User $user, array $payload, User $actor): void
    {
        if ($user->id !== $actor->id) {
            return;
        }

        if (isset($payload['role']) && $payload['role'] !== $user->role) {
            $this->fail('Anda tidak dapat mengubah peran (role) akun Anda sendiri.');
        }

        if (array_key_exists('is_active', $payload) && ! $payload['is_active']) {
            $this->fail('Anda tidak dapat menonaktifkan akun Anda sendiri.');
        }
    }

    private function guardLastAdmin(User $user, array $payload): void
    {
        if (! $user->isAdmin() || ! $user->is_active) {
            return;
        }

        $isDemoted = isset($payload['role']) && $payload['role'] !== User::ROLE_ADMIN;
        $isDeactivated = array_key_exists('is_active', $payload) && ! $payload['is_active'];

        if (($isDemoted || $isDeactivated) && $this->userRepository->countActiveAdmins($user->id) === 0) {
            $this->fail('Sistem wajib memiliki minimal satu administrator aktif.');
        }
    }

    /**
     * Token dicabut saat password diganti, akun dinonaktifkan, atau role berubah
     * agar sesi lama tidak bisa dipakai dengan hak akses lama.
     */
    private function shouldRevokeTokens(User $user, array $payload): bool
    {
        $passwordChanged = isset($payload['password']);
        $deactivated = array_key_exists('is_active', $payload) && ! $payload['is_active'];
        $roleChanged = isset($payload['role']) && $payload['role'] !== $user->role;

        return $passwordChanged || $deactivated || $roleChanged;
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['user' => [$message]]);
    }
}
