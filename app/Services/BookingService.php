<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\SendWhatsAppNotificationJob;
use App\Models\Booking;
use App\Models\Invoice;
use App\Models\Room;
use App\Models\Tenancy;
use App\Models\TenantDocument;
use App\Models\User;
use App\Repositories\Contracts\BookingRepositoryInterface;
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
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BookingService
{
    public function __construct(
        protected BookingRepositoryInterface $bookingRepository,
        protected RoomRepositoryInterface $roomRepository,
        protected TenancyRepositoryInterface $tenancyRepository,
        protected InvoiceRepositoryInterface $invoiceRepository
    ) {}

    public function getPaginated(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        return $this->bookingRepository->getPaginated($filters, $perPage);
    }

    public function findById(string $id): ?Booking
    {
        return $this->bookingRepository->findById($id);
    }

    /**
     * Submit permohonan sewa/booking publik.
     */
    public function createBooking(array $data, UploadedFile $ktpFile): Booking
    {
        $room = $this->roomRepository->findById($data['room_id']);

        if (!$room || $room->status !== 'kosong') {
            throw ValidationException::withMessages([
                'room_id' => ['Kamar yang dipilih saat ini tidak tersedia atau sedang tidak dapat dipesan.'],
            ]);
        }

        // Sanitasi dan simpan file KTP secara privat
        $extension = $ktpFile->getClientOriginalExtension();
        $randomFileName = Str::uuid()->toString() . '.' . ($extension ?: 'jpg');
        $storedPath = Storage::disk('local')->putFileAs('private/ktp', $ktpFile, $randomFileName);

        $bookingData = [
            'room_id' => $data['room_id'],
            'name' => $data['name'],
            'phone' => $data['phone'],
            'email' => $data['email'] ?? null,
            'ktp_file' => $storedPath,
            'requested_move_in' => $data['requested_move_in'],
            'status' => 'menunggu',
            'expires_at' => now()->addDays(3),
        ];

        return $this->bookingRepository->create($bookingData);
    }

    /**
     * Persetujuan booking oleh Admin dengan Pessimistic Locking anti-race condition.
     */
    public function approveBooking(string $bookingId): Booking
    {
        return DB::transaction(function () use ($bookingId) {
            $booking = $this->bookingRepository->findById($bookingId);

            if (!$booking) {
                throw ValidationException::withMessages([
                    'booking' => ['Permohonan booking tidak ditemukan.'],
                ]);
            }

            if ($booking->status !== 'menunggu') {
                throw ValidationException::withMessages([
                    'booking' => ["Booking ini sudah berstatus '{$booking->status}' dan tidak dapat disetujui kembali."],
                ]);
            }

            // Pessimistic Lock untuk mengunci baris kamar dari transaksi paralel lain
            $room = Room::where('id', $booking->room_id)->lockForUpdate()->first();

            if (!$room || $room->status !== 'kosong') {
                throw ValidationException::withMessages([
                    'room_id' => ['Kamar sudah tidak tersedia atau telah terisi oleh penyewa lain.'],
                ]);
            }

            // Cek atau buat user baru untuk calon penghuni
            $normalizedPhone = PhoneNumber::normalize((string) $booking->phone);
            $phoneCandidates = array_values(array_unique(array_filter([
                $booking->phone,
                $normalizedPhone,
                str_starts_with($normalizedPhone, '62') ? '0' . substr($normalizedPhone, 2) : null,
            ])));

            $user = User::withTrashed()
                ->where(function ($q) use ($phoneCandidates, $booking) {
                    $q->whereIn('phone', $phoneCandidates);
                    if (!empty($booking->email)) {
                        $q->orWhere('email', $booking->email);
                    }
                })
                ->first();

            if ($user) {
                if (!$user->isTenant()) {
                    throw ValidationException::withMessages([
                        'booking' => ['Nomor HP atau email sudah terdaftar sebagai akun administrator dan tidak dapat digunakan untuk akun penghuni.'],
                    ]);
                }

                if ($user->trashed()) {
                    $user->restore();
                }
            } else {
                $rawPhone = preg_replace('/[^0-9]/', '', $booking->phone);
                $cleanEmail = $booking->email ?: "penghuni.{$rawPhone}@kosanku.local";
                if (User::withTrashed()->where('email', $cleanEmail)->exists()) {
                    $cleanEmail = "penghuni.{$rawPhone}." . Str::lower(Str::random(4)) . '@kosanku.local';
                }

                $user = User::create([
                    'name' => $booking->name,
                    'email' => $cleanEmail,
                    'phone' => $booking->phone,
                    'password' => Hash::make(Str::password(10)),
                    'role' => User::ROLE_TENANT,
                    'must_change_password' => true,
                    'is_active' => true,
                ]);
            }

            // Daftarkan Tenancy aktif (gunakan harga negosiasi yang disepakati jika ada)
            $effectiveRent = $booking->agreed_price !== null
                ? (float) $booking->agreed_price
                : ($booking->offered_price !== null ? (float) $booking->offered_price : (float) $room->base_price);

            $tenancy = Tenancy::create([
                'room_id' => $room->id,
                'user_id' => $user->id,
                'tenant_name' => $booking->name,
                'tenant_phone' => $booking->phone,
                'tenant_email' => $booking->email,
                'start_date' => $booking->requested_move_in,
                'billing_due_day' => 1,
                'monthly_rent' => $effectiveRent,
                'deposit_amount' => $effectiveRent,
                'deposit_status' => 'ditahan',
                'status' => 'aktif',
            ]);

            // Buat tagihan bulan pertama sesuai harga sewa yang disepakati jika belum ada
            $moveInDate = $booking->requested_move_in
                ? Carbon::parse($booking->requested_move_in)
                : Carbon::today();
            $period = $moveInDate->format('Y-m');

            if ($effectiveRent > 0 && !Invoice::where('tenancy_id', $tenancy->id)->where('period', $period)->exists()) {
                $invoiceNumber = $this->invoiceRepository->generateInvoiceNumber($period);
                $this->invoiceRepository->create([
                    'tenancy_id' => $tenancy->id,
                    'invoice_number' => $invoiceNumber,
                    'period' => $period,
                    'total_amount' => $effectiveRent,
                    'paid_amount' => 0,
                    'status' => 'belum_bayar',
                    'due_date' => $moveInDate->copy()->addDays(3)->toDateString(),
                ], [
                    [
                        'description' => "Biaya Sewa Kamar {$room->room_number} Periode " . $moveInDate->translatedFormat('F Y'),
                        'amount' => $effectiveRent,
                        'item_type' => 'sewa',
                    ],
                ]);
            }

            // Sinkronisasi dokumen KTP dari booking ke tenant_documents
            if (!empty($booking->ktp_file)) {
                $hasKtp = TenantDocument::where('user_id', $user->id)
                    ->where('document_type', 'ktp')
                    ->exists();

                if (!$hasKtp) {
                    $ktpExtension = strtolower((string) pathinfo($booking->ktp_file, PATHINFO_EXTENSION)) ?: 'jpg';
                    $ktpMime = Storage::disk('local')->exists($booking->ktp_file)
                        ? (Storage::disk('local')->mimeType($booking->ktp_file) ?: null)
                        : null;
                    if (!$ktpMime) {
                        $ktpMime = match ($ktpExtension) {
                            'png' => 'image/png',
                            'webp' => 'image/webp',
                            'pdf' => 'application/pdf',
                            default => 'image/jpeg',
                        };
                    }
                    $ktpSize = Storage::disk('local')->exists($booking->ktp_file)
                        ? Storage::disk('local')->size($booking->ktp_file)
                        : null;

                    TenantDocument::create([
                        'user_id' => $user->id,
                        'document_type' => 'ktp',
                        'file_path' => $booking->ktp_file,
                        'original_filename' => 'KTP-' . $user->name . '.' . $ktpExtension,
                        'mime_type' => $ktpMime,
                        'file_size' => $ktpSize,
                        'is_verified' => true,
                        'verified_at' => now(),
                    ]);
                }
            }

            // Kunci kamar jadi terisi
            $room->update(['status' => 'terisi']);

            // Update status booking
            $updatedBooking = $this->bookingRepository->update($booking, [
                'status' => 'disetujui',
                'rejection_reason' => null,
            ]);

            // Dispatch asinkron notifikasi WhatsApp
            SendWhatsAppNotificationJob::dispatch(
                $booking->phone,
                "Halo {$booking->name}, permohonan booking kamar {$room->room_number} ({$room->name}) telah DISETUJUI. Akun portal Anda siap digunakan dengan No. HP {$booking->phone}. Silakan periksa dashboard untuk rincian sewa.",
                'booking_approved'
            );

            return $updatedBooking;
        });
    }

    /**
     * Penolakan booking oleh Admin.
     */
    public function rejectBooking(string $bookingId, string $reason): Booking
    {
        return DB::transaction(function () use ($bookingId, $reason) {
            $booking = $this->bookingRepository->findById($bookingId);

            if (!$booking) {
                throw ValidationException::withMessages([
                    'booking' => ['Permohonan booking tidak ditemukan.'],
                ]);
            }

            if ($booking->status !== 'menunggu') {
                throw ValidationException::withMessages([
                    'booking' => ["Booking ini sudah berstatus '{$booking->status}' dan tidak dapat diproses lagi."],
                ]);
            }

            $updatedBooking = $this->bookingRepository->update($booking, [
                'status' => 'ditolak',
                'rejection_reason' => $reason,
            ]);

            $room = $booking->room;
            $roomName = $room ? "{$room->room_number} ({$room->name})" : "kamar kos";

            // Dispatch notifikasi penolakan santun
            SendWhatsAppNotificationJob::dispatch(
                $booking->phone,
                "Halo {$booking->name}, mohon maaf permohonan booking {$roomName} belum dapat kami setujui saat ini. Alasan: {$reason}. Terima kasih atas minat Anda.",
                'booking_rejected'
            );

            return $updatedBooking;
        });
    }

    /**
     * Negosiasi harga sewa pada permohonan booking.
     */
    public function negotiateBooking(string $bookingId, array $data): Booking
    {
        return DB::transaction(function () use ($bookingId, $data) {
            $booking = $this->bookingRepository->findById($bookingId);

            if (!$booking) {
                throw ValidationException::withMessages([
                    'booking' => ['Permohonan booking tidak ditemukan.'],
                ]);
            }

            if ($booking->status !== 'menunggu') {
                throw ValidationException::withMessages([
                    'booking' => ["Booking berstatus '{$booking->status}' tidak dapat dinegosiasikan."],
                ]);
            }

            $offeredPrice = (float) $data['offered_price'];
            $party = $data['party'] ?? 'calon_penghuni';
            $notes = $data['notes'] ?? null;
            $acceptDeal = !empty($data['accept_deal']);

            \App\Models\BookingNegotiation::create([
                'booking_id' => $booking->id,
                'party' => $party,
                'offered_price' => $offeredPrice,
                'notes' => $notes,
            ]);

            $updatePayload = [
                'offered_price' => $offeredPrice,
                'negotiation_notes' => $notes,
            ];

            if ($acceptDeal) {
                $updatePayload['agreed_price'] = $offeredPrice;
            }

            return $this->bookingRepository->update($booking, $updatePayload);
        });
    }

    /**
     * Hapus (soft delete) data booking yang belum disetujui.
     */
    public function deleteBooking(string $bookingId): bool
    {
        $booking = $this->bookingRepository->findById($bookingId);

        if (!$booking) {
            throw ValidationException::withMessages([
                'booking' => ['Permohonan booking tidak ditemukan.'],
            ]);
        }

        if ($booking->status === 'disetujui') {
            throw ValidationException::withMessages([
                'booking' => ['Booking yang sudah disetujui tidak dapat dihapus karena terkait dengan sewa penghuni aktif.'],
            ]);
        }

        return $this->bookingRepository->delete($booking);
    }

    /**
     * Generate Temporary Signed URL berlaku 5 menit untuk akses privat KTP.
     */
    public function generateSignedKtpUrl(Booking $booking): string
    {
        return URL::temporarySignedRoute(
            'admin.bookings.ktp.stream',
            now()->addMinutes(5),
            ['id' => $booking->id]
        );
    }
}
