<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\SiteSettingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SiteSettingController extends Controller
{
    public function __construct(
        private readonly SiteSettingService $siteSettingService
    ) {}

    public function index(): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'message' => 'Pengaturan portal web berhasil diambil.',
            'data' => $this->siteSettingService->getAllSettings(),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'site_name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'site_tagline' => ['sometimes', 'nullable', 'string', 'max:255'],
            'hero_title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'hero_subtitle' => ['sometimes', 'nullable', 'string', 'max:500'],
            'contact_phone' => ['sometimes', 'nullable', 'string', 'max:50'],
            'contact_whatsapp' => ['sometimes', 'nullable', 'string', 'max:50'],
            'contact_email' => ['sometimes', 'nullable', 'email', 'max:150'],
            'contact_address' => ['sometimes', 'nullable', 'string', 'max:500'],
            'social_tiktok' => ['sometimes', 'nullable', 'url', 'max:500'],
            'social_instagram' => ['sometimes', 'nullable', 'url', 'max:500'],
            'announcement_banner' => ['sometimes', 'nullable', 'string', 'max:500'],
            'announcement_active' => ['sometimes', 'boolean'],
            'footer_copyright' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $updated = $this->siteSettingService->updateSettings($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Pengaturan portal web berhasil diperbarui.',
            'data' => $updated,
        ]);
    }
}

