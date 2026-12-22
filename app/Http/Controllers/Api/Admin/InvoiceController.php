<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreInvoiceRequest;
use App\Http\Requests\UpdateInvoiceRequest;
use App\Http\Requests\UpdateInvoiceStatusRequest;
use App\Http\Resources\InvoiceResource;
use App\Services\InvoiceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class InvoiceController extends Controller
{
    public function __construct(
        private readonly InvoiceService $invoiceService
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->only(['status', 'period', 'tenancy_id', 'property_id', 'search']);
        $perPage = $request->boolean('all')
            ? max(\App\Models\Invoice::count(), 1)
            : max(1, min((int) $request->get('per_page', 15), 200));

        $invoices = $this->invoiceService->getPaginatedInvoices($filters, $perPage);
        $summary = $this->invoiceService->getInvoiceSummary($filters);

        return InvoiceResource::collection($invoices)->additional([
            'summary' => $summary,
        ]);
    }

    public function store(StoreInvoiceRequest $request): JsonResponse
    {
        $invoice = $this->invoiceService->createManualInvoice($request->validated());

        return response()->json([
            'message' => 'Tagihan berhasil dibuat.',
            'data' => new InvoiceResource($invoice),
        ], 201);
    }

    public function show(string $id): JsonResponse
    {
        $invoice = $this->invoiceService->getInvoiceById($id);

        return response()->json([
            'data' => new InvoiceResource($invoice),
        ]);
    }

    public function update(UpdateInvoiceRequest $request, string $id): JsonResponse
    {
        $invoice = $this->invoiceService->updateInvoice($id, $request->validated());

        return response()->json([
            'message' => 'Tagihan berhasil diperbarui.',
            'data' => new InvoiceResource($invoice),
        ]);
    }

    public function updateStatus(UpdateInvoiceStatusRequest $request, string $id): JsonResponse
    {
        $invoice = $this->invoiceService->updateStatus(
            $id,
            $request->validated('status'),
            $request->user()?->id ? (string) $request->user()->id : null
        );

        return response()->json([
            'message' => 'Status tagihan berhasil diperbarui.',
            'data' => new InvoiceResource($invoice),
        ]);
    }

    public function destroy(string $id): JsonResponse
    {
        $this->invoiceService->deleteInvoice($id);

        return response()->json([
            'message' => 'Tagihan berhasil dihapus.',
        ]);
    }
}
