<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Room;
use App\Models\Tenancy;
use App\Models\User;
use App\Repositories\Contracts\InvoiceRepositoryInterface;
use App\Repositories\Contracts\RoomRepositoryInterface;
use App\Repositories\Contracts\TenancyRepositoryInterface;
use App\Support\PhoneNumber;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TenancyService
{
    public function __construct(
        private readonly TenancyRepositoryInterface $tenancyRepository,
        private readonly RoomRepositoryInterface $roomRepository,
        private readonly InvoiceRepositoryInterface $invoiceRepository
    ) {}

    public function getPaginatedTenancies(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        return $this->tenancyRepository->getPaginated($filters, $perPage);
    }

    public function getTenancySummary(array $filters = []): array
    {
        return $this->tenancyRepository->getSummary($filters);
    }

    public function getTenancyById(string $id): Tenancy
    {
        $tenancy = $this->tenancyRepository->findById($id);
        if (!$tenancy) {
            throw ValidationException::withMessages(['tenancy' => ['Data penyewa tidak ditemukan.']]);
        }
        return $tenancy;
    }

    public function createTenancy(array $data, bool $createFirstInvoice = true, ?UploadedFile $documentFile = null): Tenancy
    {
        return DB::transaction(function () use ($data, $createFirstInvoice, $documentFile) {
            $room = $this->roomRepository->findById($data['room_id']);
            if (!$room) {
                throw ValidationException::withMessages(['room_id' => ['Kamar tidak ditemukan.']]);
            }

            if ($room->status !== 'kosong') {
                throw ValidationException::withMessages([
                    'room_id' => ["Kamar nomor {$room->room_number} sedang tidak berstatus kosong (status: {$room->status})."],
                ]);
            }

            // Simpan record tenancy (deposit opsional, default 0)
            $data['deposit_amount'] = isset($data['deposit_amount']) && $data['deposit_amount'] !== '' ? (float) $data['deposit_amount'] : 0.0;
            $data['monthly_rent'] = isset($data['monthly_rent']) && $data['monthly_rent'] !== '' && $data['monthly_rent'] !== null
                ? (float) $data['monthly_rent']
                : null;
            $data['status'] = 'aktif';
            $data['deposit_status'] = 'ditahan';

            if (empty($data['user_id'])) {
                $linkedUserId = $this->resolveOrCreateTenantUser($data);
                if ($linkedUserId !== null) {
                    $data['user_id'] = $linkedUserId;
                }
            }

            $tenancy = $this->tenancyRepository->create($data);

            if ($documentFile) {
                $extension = $documentFile->getClientOriginalExtension() ?: 'jpg';
                $randomFileName = Str::uuid()->toString() . '.' . $extension;
                $storedPath = Storage::disk('local')->putFileAs("private/tenancy-documents/{$tenancy->id}", $documentFile, $randomFileName);

                $tenancy->update([
                    'document_type' => $data['document_type'] ?? 'ktp',
                    'document_path' => $storedPath,
                    'document_original_name' => $documentFile->getClientOriginalName(),
                ]);
            }

            // Update kamar menjadi terisi
            $this->roomRepository->update($room, ['status' => 'terisi']);

            // Buat invoice pertama otomatis jika dicentang
            if ($createFirstInvoice) {
                $startDate = Carbon::parse($data['start_date']);
                $period = $startDate->format('Y-m');
                $invoiceNumber = $this->invoiceRepository->generateInvoiceNumber($period);

                $rentAmount = $data['monthly_rent'] ?? (float) $room->base_price;
                $depositAmount = isset($data['deposit_amount']) ? (float) $data['deposit_amount'] : 0.0;
                $totalAmount = $rentAmount + $depositAmount;

                $items = [
                    [
                        'description' => "Biaya Sewa Kamar {$room->room_number} Periode " . $startDate->translatedFormat('F Y'),
                        'amount' => $rentAmount,
                        'item_type' => 'sewa',
                    ],
                ];

                if ($depositAmount > 0) {
                    $items[] = [
                        'description' => "Uang Jaminan / Deposit Awal Sewa Kamar {$room->room_number}",
                        'amount' => $depositAmount,
                        'item_type' => 'deposit',
                    ];
                }

                $dueDate = $startDate->copy()->addDays(3)->toDateString();

                $this->invoiceRepository->create([
                    'tenancy_id' => $tenancy->id,
                    'invoice_number' => $invoiceNumber,
                    'period' => $period,
                    'total_amount' => $totalAmount,
                    'paid_amount' => 0,
                    'status' => 'belum_bayar',
                    'due_date' => $dueDate,
                ], $items);
            }

            return $tenancy->fresh(['room', 'invoices.items']);
        });
    }

    public function updateTenancy(string $id, array $data, ?UploadedFile $documentFile = null): Tenancy
    {
        $tenancy = $this->getTenancyById($id);
        $previousDueDay = (int) $tenancy->billing_due_day;

        return DB::transaction(function () use ($tenancy, $data, $documentFile, $previousDueDay) {
            if (!empty($data['room_id']) && $data['room_id'] !== $tenancy->room_id) {
                if ($tenancy->status !== 'aktif') {
                    throw ValidationException::withMessages([
                        'room_id' => ['Kamar tidak dapat diubah karena status sewa sudah tidak aktif.'],
                    ]);
                }

                $newRoom = $this->roomRepository->findById($data['room_id']);
                if (!$newRoom) {
                    throw ValidationException::withMessages(['room_id' => ['Kamar tujuan tidak ditemukan.']]);
                }

                if ($newRoom->status !== 'kosong') {
                    throw ValidationException::withMessages([
                        'room_id' => ["Kamar nomor {$newRoom->room_number} sedang tidak berstatus kosong (status: {$newRoom->status})."],
                    ]);
                }

                $oldRoom = $this->roomRepository->findById($tenancy->room_id);
                if ($oldRoom) {
                    $this->roomRepository->update($oldRoom, ['status' => 'kosong']);
                }
                $this->roomRepository->update($newRoom, ['status' => 'terisi']);
            }

            if (array_key_exists('deposit_amount', $data)) {
                $data['deposit_amount'] = ($data['deposit_amount'] !== '' && $data['deposit_amount'] !== null)
                    ? (float) $data['deposit_amount']
                    : 0.0;
            }

            if (array_key_exists('monthly_rent', $data)) {
                $data['monthly_rent'] = ($data['monthly_rent'] !== '' && $data['monthly_rent'] !== null)
                    ? (float) $data['monthly_rent']
                    : null;
            }

            $tenancy = $this->tenancyRepository->update($tenancy, $data);

            if ((int) $tenancy->billing_due_day !== $previousDueDay) {
                $this->syncUnpaidInvoiceDueDates($tenancy);
            }

            if ($documentFile) {
                if ($tenancy->document_path && Storage::disk('local')->exists($tenancy->document_path)) {
                    Storage::disk('local')->delete($tenancy->document_path);
                }

                $extension = $documentFile->getClientOriginalExtension() ?: 'jpg';
                $randomFileName = Str::uuid()->toString() . '.' . $extension;
                $storedPath = Storage::disk('local')->putFileAs("private/tenancy-documents/{$tenancy->id}", $documentFile, $randomFileName);

                $tenancy->update([
                    'document_type' => $data['document_type'] ?? $tenancy->document_type ?? 'ktp',
                    'document_path' => $storedPath,
                    'document_original_name' => $documentFile->getClientOriginalName(),
                ]);
            }

            return $tenancy->fresh(['room.owner', 'room.property', 'invoices.items']);
        });
    }

    public function checkout(string $id, array $checkoutData): Tenancy
    {
        $tenancy = $this->getTenancyById($id);

        if ($tenancy->status !== 'aktif') {
            throw ValidationException::withMessages([
                'tenancy' => ['Hanya sewa dengan status aktif yang dapat dilakukan proses checkout.'],
            ]);
        }

        return DB::transaction(function () use ($tenancy, $checkoutData) {
            $depositDeduction = isset($checkoutData['deposit_deduction']) && $checkoutData['deposit_deduction'] !== ''
                ? (float) $checkoutData['deposit_deduction']
                : 0.0;
            $depositAmount = (float) ($tenancy->deposit_amount ?? 0);

            $depositStatus = 'dikembalikan';
            if ($depositDeduction > 0) {
                $depositStatus = ($depositDeduction >= $depositAmount) ? 'dipotong' : 'dipotong';
            }

            $checkoutDate = !empty($checkoutData['checkout_date'])
                ? $checkoutData['checkout_date']
                : Carbon::now()->toDateString();

            $updateData = [
                'status' => 'selesai',
                'checkout_date' => $checkoutDate,
                'deposit_deduction' => $depositDeduction,
                'deduction_reason' => $checkoutData['deduction_reason'] ?? null,
                'deposit_status' => $depositStatus,
            ];

            $updatedTenancy = $this->tenancyRepository->update($tenancy, $updateData);

            // Kembalikan status kamar ke kosong (atau status tujuan seperti maintenance jika ditentukan)
            $nextRoomStatus = !empty($checkoutData['next_room_status']) ? $checkoutData['next_room_status'] : 'kosong';
            $room = $this->roomRepository->findById($tenancy->room_id);
            if ($room) {
                $this->roomRepository->update($room, ['status' => $nextRoomStatus]);
            }

            return $updatedTenancy->fresh(['room', 'invoices']);
        });
    }

    public function deleteTenancy(string $id): bool
    {
        $tenancy = $this->getTenancyById($id);

        if ($tenancy->status === 'aktif') {
            throw ValidationException::withMessages([
                'tenancy' => ['Data penyewa yang masih berstatus aktif tidak dapat dihapus. Lakukan checkout terlebih dahulu.'],
            ]);
        }

        return $this->tenancyRepository->delete($tenancy);
    }

    /**
     * Link existing penyewa account or auto-provision a new tenant user when creating tenancy.
     */
    private function resolveOrCreateTenantUser(array $data): ?string
    {
        $rawPhone = trim((string) ($data['tenant_phone'] ?? ''));
        $normalizedPhone = $rawPhone !== '' ? PhoneNumber::normalize($rawPhone) : '';
        $email = trim((string) ($data['tenant_email'] ?? ''));

        $phoneCandidates = array_values(array_unique(array_filter([
            $rawPhone,
            $normalizedPhone,
            str_starts_with($normalizedPhone, '62') ? '0' . substr($normalizedPhone, 2) : null,
        ])));

        if (empty($phoneCandidates) && $email === '') {
            return null;
        }

        $existing = User::withTrashed()
            ->where(function ($q) use ($phoneCandidates, $email) {
                $hasClause = false;
                if (!empty($phoneCandidates)) {
                    $q->whereIn('phone', $phoneCandidates);
                    $hasClause = true;
                }
                if ($email !== '') {
                    $hasClause ? $q->orWhere('email', $email) : $q->where('email', $email);
                }
            })
            ->first();

        if ($existing) {
            if (!$existing->isTenant()) {
                return null;
            }
            if ($existing->trashed()) {
                $existing->restore();
            }

            return $existing->id;
        }

        $targetPhone = $rawPhone !== '' ? $rawPhone : null;
        $targetEmail = $email;
        if ($targetEmail === '') {
            $base = $normalizedPhone !== '' ? $normalizedPhone : Str::lower(Str::random(8));
            $targetEmail = "penghuni.{$base}@kosanku.local";
            if (User::withTrashed()->where('email', $targetEmail)->exists()) {
                $targetEmail = "penghuni.{$base}." . Str::lower(Str::random(4)) . '@kosanku.local';
            }
        }

        $nik = trim((string) ($data['tenant_nik'] ?? ''));
        $validNik = preg_match('/^[0-9]{16}$/', $nik)
            && !User::withTrashed()->where('nik', $nik)->exists()
            ? $nik
            : null;

        $user = User::create([
            'name' => (string) $data['tenant_name'],
            'email' => $targetEmail,
            'phone' => $targetPhone,
            'nik' => $validNik,
            'password' => Hash::make(Str::password(10)),
            'role' => User::ROLE_TENANT,
            'must_change_password' => true,
            'is_active' => true,
        ]);

        return $user->id;
    }

    /**
     * Sync staged due dates on active unpaid invoices when tenancy billing_due_day changes.
     */
    private function syncUnpaidInvoiceDueDates(Tenancy $tenancy): void
    {
        $unpaidInvoices = $tenancy->invoices()
            ->whereIn('status', ['belum_bayar', 'sebagian_dibayar', 'terlambat'])
            ->get();

        foreach ($unpaidInvoices as $invoice) {
            $periodMonth = null;
            if (preg_match('/^\d{4}-\d{2}$/', (string) $invoice->period)) {
                $periodMonth = Carbon::createFromFormat('Y-m', (string) $invoice->period)->startOfMonth();
            } elseif ($invoice->due_date) {
                $periodMonth = Carbon::parse($invoice->due_date)->startOfMonth();
            }

            if (!$periodMonth) {
                continue;
            }

            $dueDay = min(max((int) $tenancy->billing_due_day, 1), $periodMonth->daysInMonth);
            $baseDue = $periodMonth->copy()->setDay($dueDay);

            $invoice->update([
                'due_date' => $baseDue->toDateString(),
                'due_date_2' => $baseDue->copy()->addDays(3)->toDateString(),
                'due_date_3' => $baseDue->copy()->addDays(7)->toDateString(),
            ]);
        }
    }
}
