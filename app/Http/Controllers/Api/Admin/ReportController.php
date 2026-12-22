<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\ReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

class ReportController extends Controller
{
    public function __construct(
        private readonly ReportService $reportService
    ) {}

    /**
     * Get financial income summary, category distribution, and cash flow trend.
     */
    public function income(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'month' => ['nullable', 'integer', 'between:0,12'],
            'year' => ['nullable', 'integer', 'between:2020,2035'],
            'property_id' => ['nullable', 'uuid'],
        ]);

        $month = isset($validated['month']) ? (int) $validated['month'] : null;
        $year = isset($validated['year']) ? (int) $validated['year'] : null;

        $summary = $this->reportService->getFinancialSummary(
            $month,
            $year,
            $validated['property_id'] ?? null
        );

        return response()->json([
            'data' => $summary,
        ]);
    }

    /**
     * Laporan per Kosan / Properti beserta rincian per nomor pintu.
     */
    public function properties(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'month' => ['nullable', 'integer', 'between:0,12'],
            'year' => ['nullable', 'integer', 'between:2020,2035'],
            'property_id' => ['nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:120'],
        ]);

        $data = $this->reportService->getPropertiesReport(
            isset($validated['month']) ? (int) $validated['month'] : null,
            isset($validated['year']) ? (int) $validated['year'] : null,
            $validated['property_id'] ?? null,
            $validated['search'] ?? null
        );

        return response()->json(['data' => $data]);
    }

    /**
     * Laporan per Pemilik.
     */
    public function owners(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'month' => ['nullable', 'integer', 'between:0,12'],
            'year' => ['nullable', 'integer', 'between:2020,2035'],
            'owner_id' => ['nullable', 'uuid'],
            'property_id' => ['nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:120'],
        ]);

        $data = $this->reportService->getOwnersReport(
            isset($validated['month']) ? (int) $validated['month'] : null,
            isset($validated['year']) ? (int) $validated['year'] : null,
            $validated['owner_id'] ?? null,
            $validated['property_id'] ?? null,
            $validated['search'] ?? null
        );

        return response()->json(['data' => $data]);
    }

    /**
     * Laporan yang Belum Tertagih (Uncollected / Piutang).
     */
    public function uncollected(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'month' => ['nullable', 'integer', 'between:0,12'],
            'year' => ['nullable', 'integer', 'between:2020,2035'],
            'owner_id' => ['nullable', 'uuid'],
            'property_id' => ['nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:120'],
        ]);

        $data = $this->reportService->getUncollectedReport(
            isset($validated['month']) ? (int) $validated['month'] : null,
            isset($validated['year']) ? (int) $validated['year'] : null,
            $validated['owner_id'] ?? null,
            $validated['property_id'] ?? null,
            $validated['search'] ?? null
        );

        return response()->json(['data' => $data]);
    }

    /**
     * Laporan Tertagih (Collected / Lunas).
     */
    public function collected(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'month' => ['nullable', 'integer', 'between:0,12'],
            'year' => ['nullable', 'integer', 'between:2020,2035'],
            'owner_id' => ['nullable', 'uuid'],
            'property_id' => ['nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:120'],
        ]);

        $data = $this->reportService->getCollectedReport(
            isset($validated['month']) ? (int) $validated['month'] : null,
            isset($validated['year']) ? (int) $validated['year'] : null,
            $validated['owner_id'] ?? null,
            $validated['property_id'] ?? null,
            $validated['search'] ?? null
        );

        return response()->json(['data' => $data]);
    }

    /**
     * Export financial or kosan report to PDF or Excel.
     */
    public function export(Request $request): Response|BinaryFileResponse
    {
        $validated = $request->validate([
            'format' => ['required', 'string', 'in:pdf,excel,xlsx'],
            'type' => ['nullable', 'string', 'in:cashflow,properties,owners,uncollected,collected'],
            'month' => ['nullable', 'integer', 'between:0,12'],
            'year' => ['nullable', 'integer', 'between:2020,2035'],
            'property_id' => ['nullable', 'uuid'],
            'owner_id' => ['nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:120'],
        ]);

        $month = isset($validated['month']) ? (int) $validated['month'] : null;
        $year = isset($validated['year']) ? (int) $validated['year'] : null;
        $format = $validated['format'];
        $type = $validated['type'] ?? 'cashflow';
        $propertyId = $validated['property_id'] ?? null;
        $ownerId = $validated['owner_id'] ?? null;
        $search = $validated['search'] ?? null;

        if ($format === 'excel' || $format === 'xlsx') {
            return $this->reportService->exportExcel($month, $year, $type, $propertyId, $ownerId, $search);
        }

        $pdf = $this->reportService->exportPdf($month, $year, $type, $propertyId, $ownerId, $search);
        $periodSlug = ($month !== null && $month > 0 ? "{$month}-" : '') . ($year ?? date('Y'));
        $prefix = $type === 'properties' ? 'laporan-kosan' : ($type === 'cashflow' ? 'laporan-keuangan-kos' : "laporan-{$type}");

        return $pdf->download("{$prefix}-{$periodSlug}.pdf");
    }
}
