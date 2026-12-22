<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\CheckoutTenancyRequest;
use App\Http\Requests\StoreTenancyRequest;
use App\Http\Requests\UpdateTenancyRequest;
use App\Http\Resources\TenancyResource;
use App\Services\TenancyService;
use App\Support\FilenameSanitizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class TenancyController extends Controller
{
    public function __construct(
        private readonly TenancyService $tenancyService
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->only(['status', 'room_id', 'property_id', 'search']);
        $perPage = $request->boolean('all')
            ? max(\App\Models\Tenancy::count(), 1)
            : max(1, min((int) $request->get('per_page', 15), 200));

        $tenancies = $this->tenancyService->getPaginatedTenancies($filters, $perPage);
        $summary = $this->tenancyService->getTenancySummary($filters);

        return TenancyResource::collection($tenancies)->additional([
            'summary' => $summary,
        ]);
    }

    public function store(StoreTenancyRequest $request): JsonResponse
    {
        $data = $request->safe()->except(['create_first_invoice', 'document']);
        $createFirstInvoice = $request->boolean('create_first_invoice', true);
        $documentFile = $request->file('document');

        $tenancy = $this->tenancyService->createTenancy($data, $createFirstInvoice, $documentFile);

        return response()->json([
            'message' => 'Pendaftaran penyewa berhasil disimpan.',
            'data' => new TenancyResource($tenancy),
        ], 201);
    }

    public function show(string $id): JsonResponse
    {
        $tenancy = $this->tenancyService->getTenancyById($id);

        return response()->json([
            'data' => new TenancyResource($tenancy),
        ]);
    }

    public function update(UpdateTenancyRequest $request, string $id): JsonResponse
    {
        $data = $request->safe()->except(['document']);
        $documentFile = $request->file('document');

        $tenancy = $this->tenancyService->updateTenancy($id, $data, $documentFile);

        return response()->json([
            'message' => 'Data penyewa berhasil diperbarui.',
            'data' => new TenancyResource($tenancy),
        ]);
    }

    public function checkout(CheckoutTenancyRequest $request, string $id): JsonResponse
    {
        $tenancy = $this->tenancyService->checkout($id, $request->validated());

        return response()->json([
            'message' => 'Proses checkout penyewa berhasil diselesaikan.',
            'data' => new TenancyResource($tenancy),
        ]);
    }

    public function destroy(string $id): JsonResponse
    {
        $this->tenancyService->deleteTenancy($id);

        return response()->json([
            'message' => 'Data riwayat penyewa berhasil dihapus.',
        ]);
    }

    public function streamDocument(string $id): BinaryFileResponse|JsonResponse
    {
        $tenancy = $this->tenancyService->getTenancyById($id);

        if (!$tenancy->document_path) {
            return response()->json(['message' => 'Dokumen penyewa tidak ditemukan.'], 404);
        }

        $filePath = Storage::disk('local')->path($tenancy->document_path);

        if (!file_exists($filePath)) {
            return response()->json(['message' => 'File fisik dokumen tidak ditemukan di server.'], 404);
        }

        $mimeType = mime_content_type($filePath) ?: 'application/octet-stream';
        $safeFilename = FilenameSanitizer::safeFilename(
            $tenancy->document_original_name ?: basename($filePath),
            'tenancy-document'
        );

        return response()->file($filePath, [
            'Content-Type' => $mimeType,
            'Content-Disposition' => 'inline; filename="' . $safeFilename . '"',
        ]);
    }
}
