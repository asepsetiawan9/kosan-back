<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Exports\TabularReportExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreAdminPaymentRequest;
use App\Http\Requests\VerifyPaymentRequest;
use App\Http\Resources\PaymentResource;
use App\Models\Payment;
use App\Repositories\Contracts\PaymentRepositoryInterface;
use App\Services\ManualPaymentService;
use App\Support\FilenameSanitizer;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PaymentController extends Controller
{
    public function __construct(
        protected PaymentRepositoryInterface $paymentRepository,
        protected ManualPaymentService $manualPaymentService
    ) {}

    /**
     * Get paginated payment history with aggregated summary.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $this->extractFilters($request);
        $perPage = (int) $request->input('per_page', 15);

        $payments = $this->paymentRepository->getPaginated($filters, $perPage);
        $summary = $this->paymentRepository->getSummary($filters);

        return PaymentResource::collection($payments)->additional([
            'summary' => $summary,
        ]);
    }

    /**
     * Record a manual payment directly by admin.
     */
    public function store(StoreAdminPaymentRequest $request): JsonResponse
    {
        try {
            $payment = $this->manualPaymentService->recordAdminPayment(
                $request->validated(),
                $request->user(),
                $request->file('proof_file')
            );

            return response()->json([
                'success' => true,
                'message' => 'Pembayaran berhasil dicatat ke riwayat pembayaran.',
                'data' => new PaymentResource($payment),
            ], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Export filtered payment history to Excel (.xlsx) or PDF.
     */
    public function export(Request $request): Response|BinaryFileResponse
    {
        $validated = $request->validate([
            'format' => ['required', 'string', 'in:pdf,excel,xlsx'],
        ]);

        $filters = $this->extractFilters($request);
        $payments = $this->paymentRepository->getFiltered($filters);

        $headings = [
            'Waktu Pembayaran',
            'No. Tagihan',
            'Periode',
            'Kosan',
            'No. Pintu',
            'Penghuni',
            'Metode',
            'Sumber',
            'Status',
            'Nominal (Rp)',
            'Verifikator',
            'Catatan',
        ];

        $rows = $payments->map(function (Payment $p) {
            $timestamp = $p->verified_at ?? $p->created_at;
            $tenancy = $p->invoice?->tenancy;
            $room = $tenancy?->room;

            return [
                $timestamp ? Carbon::parse($timestamp)->translatedFormat('d/m/Y H:i') : '-',
                $p->invoice?->invoice_number ?? '-',
                $p->invoice?->period ?? '-',
                $room?->property?->name ?? '-',
                $room?->room_number ?? '-',
                $tenancy?->tenant_name ?? '-',
                $p->method === 'gateway' ? 'Gateway (' . strtoupper($p->gateway_provider ?? 'Auto') . ')' : 'Transfer / Tunai',
                strtoupper((string) ($p->source ?? 'web')),
                strtoupper((string) $p->status),
                'Rp ' . number_format((float) $p->amount, 0, ',', '.'),
                $p->verifier?->name ?? 'Otomatis Sistem',
                $p->notes ?? '-',
            ];
        })->values();

        $month = (int) ($filters['month'] ?? 0);
        $year = (int) ($filters['year'] ?? 0);
        $periodLabel = match (true) {
            $year > 0 && $month > 0 => Carbon::createFromDate($year, $month, 1)->translatedFormat('F Y'),
            $year > 0 => "Tahun {$year}",
            default => 'Semua Periode',
        };
        $slug = strtolower(trim((string) preg_replace('/[^A-Za-z0-9-]+/', '-', $periodLabel)));

        if ($validated['format'] === 'excel' || $validated['format'] === 'xlsx') {
            return Excel::download(
                new TabularReportExport($rows, $headings),
                "riwayat-pembayaran-{$slug}.xlsx"
            );
        }

        $pdf = Pdf::loadView('pdf.collection_report', [
            'title' => 'Riwayat Pembayaran Sewa Kosan',
            'period_label' => $periodLabel,
            'headings' => $headings,
            'rows' => $rows->all(),
            'printed_at' => Carbon::now()->translatedFormat('d F Y H:i'),
        ])->setPaper('a4', 'landscape');

        return $pdf->download("riwayat-pembayaran-{$slug}.pdf");
    }

    /**
     * Get detailed payment record.
     */
    public function show(string $id): JsonResponse
    {
        $payment = $this->paymentRepository->findById($id);
        if (!$payment) {
            return response()->json([
                'success' => false,
                'message' => 'Data pembayaran tidak ditemukan.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => new PaymentResource($payment),
        ]);
    }

    /**
     * Stream protected manual payment proof file via Temporary Signed URL.
     */
    public function streamProof(string $id): StreamedResponse|JsonResponse
    {
        $payment = Payment::find($id);

        if (!$payment || !$payment->proof_file) {
            return response()->json([
                'success' => false,
                'message' => 'Berkas bukti pembayaran tidak ditemukan atau telah kedaluwarsa.',
            ], 404);
        }

        $diskName = match (true) {
            Storage::disk('local')->exists($payment->proof_file) => 'local',
            Storage::disk('public')->exists($payment->proof_file) => 'public',
            default => null,
        };

        if ($diskName === null) {
            return response()->json([
                'success' => false,
                'message' => 'Berkas bukti pembayaran tidak ditemukan atau telah kedaluwarsa.',
            ], 404);
        }

        $disk = Storage::disk($diskName);
        $mimeType = $disk->mimeType($payment->proof_file) ?: 'application/octet-stream';
        $ext = pathinfo($payment->proof_file, PATHINFO_EXTENSION);
        $safeFilename = FilenameSanitizer::safeFilename(
            'proof-' . $payment->id . ($ext !== '' ? '.' . $ext : ''),
            'payment-proof'
        );

        return $disk->response($payment->proof_file, null, [
            'Content-Type' => $mimeType,
            'Content-Disposition' => 'inline; filename="' . $safeFilename . '"',
        ]);
    }

    /**
     * Verify (approve or reject) a pending manual payment.
     */
    public function verify(VerifyPaymentRequest $request, string $id): JsonResponse
    {
        $payment = $this->paymentRepository->findById($id);
        if (!$payment) {
            return response()->json([
                'success' => false,
                'message' => 'Data pembayaran tidak ditemukan.',
            ], 404);
        }

        try {
            $verifiedPayment = $this->manualPaymentService->verifyPayment(
                $payment,
                $request->validated('action'),
                $request->validated('notes'),
                $request->user()
            );

            return response()->json([
                'success' => true,
                'message' => $request->validated('action') === 'approve'
                    ? 'Pembayaran berhasil diverifikasi dan saldo tagihan telah diperbarui.'
                    : 'Pembayaran transfer telah ditolak.',
                'data' => new PaymentResource($verifiedPayment),
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function extractFilters(Request $request): array
    {
        return $request->only([
            'status',
            'method',
            'source',
            'is_duplicate_suspect',
            'invoice_id',
            'tenancy_id',
            'property_id',
            'month',
            'year',
            'date_from',
            'date_to',
            'search',
        ]);
    }
}
