<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\RejectBookingRequest;
use App\Http\Resources\BookingResource;
use App\Models\Booking;
use App\Services\BookingService;
use App\Support\FilenameSanitizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class BookingApprovalController extends Controller
{
    public function __construct(
        protected BookingService $bookingService
    ) {}

    /**
     * List seluruh pengajuan booking untuk admin.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = [
            'status' => $request->query('status'),
            'room_id' => $request->query('room_id'),
            'search' => $request->query('search'),
        ];

        $perPage = (int) $request->query('per_page', 15);
        $bookings = $this->bookingService->getPaginated($filters, $perPage);

        return BookingResource::collection($bookings);
    }

    /**
     * Detail booking dengan signed URL preview KTP.
     */
    public function show(string $id): BookingResource|JsonResponse
    {
        $booking = $this->bookingService->findById($id);

        if (!$booking) {
            return response()->json(['message' => 'Permohonan booking tidak ditemukan.'], 404);
        }

        return new BookingResource($booking);
    }

    /**
     * Streaming / download berkas KTP aman via Temporary Signed Route (5 min expiry).
     */
    public function streamKtp(Request $request, string $id): BinaryFileResponse|JsonResponse
    {
        $booking = Booking::find($id);

        if (!$booking) {
            return response()->json(['message' => 'Data booking tidak ditemukan.'], 404);
        }

        if (!Storage::disk('local')->exists($booking->ktp_file)) {
            return response()->json(['message' => 'Berkas KTP tidak ditemukan di media penyimpanan.'], 404);
        }

        $filePath = Storage::disk('local')->path($booking->ktp_file);
        $mimeType = Storage::disk('local')->mimeType($booking->ktp_file) ?: 'application/octet-stream';
        $ext = pathinfo($booking->ktp_file, PATHINFO_EXTENSION);
        $safeFilename = FilenameSanitizer::safeFilename(
            'ktp-' . $booking->id . ($ext !== '' ? '.' . $ext : ''),
            'ktp-document'
        );

        return response()->file($filePath, [
            'Content-Type' => $mimeType,
            'Cache-Control' => 'no-cache, private',
            'Content-Disposition' => 'inline; filename="' . $safeFilename . '"',
        ]);
    }

    /**
     * Persetujuan booking oleh admin.
     */
    public function approve(string $id): JsonResponse
    {
        $booking = $this->bookingService->approveBooking($id);

        return response()->json([
            'message' => 'Permohonan booking berhasil disetujui. Kamar telah dialokasikan dan akun penghuni berhasil disiapkan.',
            'data' => new BookingResource($booking),
        ]);
    }

    /**
     * Penolakan booking oleh admin.
     */
    public function reject(RejectBookingRequest $request, string $id): JsonResponse
    {
        $booking = $this->bookingService->rejectBooking($id, $request->validated('reason'));

        return response()->json([
            'message' => 'Permohonan booking berhasil ditolak.',
            'data' => new BookingResource($booking),
        ]);
    }

    /**
     * Negosiasi harga sewa pada permohonan booking.
     */
    public function negotiate(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'offered_price' => ['required', 'numeric', 'min:0'],
            'party' => ['nullable', 'in:admin,calon_penghuni'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'accept_deal' => ['nullable', 'boolean'],
        ]);

        $booking = $this->bookingService->negotiateBooking($id, $validated);

        return response()->json([
            'message' => !empty($validated['accept_deal'])
                ? 'Harga negosiasi berhasil disepakati.'
                : 'Tawaran negosiasi harga berhasil dicatat.',
            'data' => new BookingResource($booking),
        ]);
    }

    /**
     * Hapus (soft delete) booking oleh admin.
     */
    public function destroy(string $id): JsonResponse
    {
        $this->bookingService->deleteBooking($id);

        return response()->json([
            'message' => 'Data booking berhasil dihapus.',
        ]);
    }
}
