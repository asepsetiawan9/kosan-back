<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\DataImportExportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class DataImportController extends Controller
{
    public function __construct(
        private readonly DataImportExportService $importService
    ) {}

    public function downloadTemplate(Request $request): BinaryFileResponse
    {
        $validated = $request->validate([
            'type' => ['required', 'in:properties,owners,rooms,tenancies'],
        ]);

        $fileInfo = $this->importService->generateTemplateFile($validated['type']);

        return response()->download($fileInfo['path'], $fileInfo['filename'], [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    public function import(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['required', 'in:properties,owners,rooms,tenancies'],
            'file' => ['required', 'file', 'mimes:xlsx,xls,csv', 'max:10240'],
        ]);

        $summary = $this->importService->import($validated['type'], $request->file('file'));

        return response()->json([
            'message' => "Import selesai: {$summary['created']} ditambahkan, {$summary['updated']} diperbarui, {$summary['skipped']} dilewati.",
            'data' => $summary,
        ]);
    }
}
