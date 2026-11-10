<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateSiteSettingsRequest;
use App\Http\Requests\Admin\UploadSiteImageRequest;
use App\Services\SiteSettingService;
use Illuminate\Http\JsonResponse;

class SiteSettingController extends Controller
{
    public function __construct(
        private readonly SiteSettingService $siteSettingService
    ) {}

    public function index(): JsonResponse
    {
        return $this->respond('Pengaturan portal web berhasil diambil.', $this->siteSettingService->getAllSettings());
    }

    public function update(UpdateSiteSettingsRequest $request): JsonResponse
    {
        $updated = $this->siteSettingService->updateSettings($request->validated());

        return $this->respond('Pengaturan portal web berhasil diperbarui.', $updated);
    }

    public function uploadImage(UploadSiteImageRequest $request, string $key): JsonResponse
    {
        $updated = $this->siteSettingService->uploadImage($key, $request->file('image'));

        return $this->respond('Gambar portal web berhasil diunggah.', $updated);
    }

    public function deleteImage(string $key): JsonResponse
    {
        $updated = $this->siteSettingService->deleteImage($key);

        return $this->respond('Gambar portal web dikembalikan ke bawaan.', $updated);
    }

    private function respond(string $message, array $data): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'message' => $message,
            'data' => $data,
        ]);
    }
}
