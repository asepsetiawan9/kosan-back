<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\SiteSetting;
use Illuminate\Support\Facades\DB;

class SiteSettingService
{
    private const DEFAULTS = [
        'site_name' => 'KosanKu',
        'site_tagline' => 'Sistem Informasi Manajemen Hunian & Kos-kosan Modern',
        'hero_title' => 'Temukan Hunian Nyaman & Modern Impian Anda',
        'hero_subtitle' => 'Pilihan kos eksklusif dengan fasilitas lengkap, pengelolaan profesional, dan proses pemesanan transparan.',
        'contact_phone' => '0812-3456-7890',
        'contact_whatsapp' => '6281234567890',
        'contact_email' => 'admin@kosanku.id',
        'contact_address' => 'Jl. Sudirman No. 123, Jakarta Selatan',
        'social_tiktok' => 'https://www.tiktok.com/@kosanku.official',
        'social_instagram' => 'https://www.instagram.com/kosanku.official',
        'announcement_banner' => '',
        'announcement_active' => 'false',
        'footer_copyright' => '© 2026 KosanKu. Hak Cipta Dilindungi.',
    ];

    private const KEY_GROUPS = [
        'site_name' => 'general',
        'site_tagline' => 'general',
        'hero_title' => 'hero',
        'hero_subtitle' => 'hero',
        'contact_phone' => 'contact',
        'contact_whatsapp' => 'contact',
        'contact_email' => 'contact',
        'contact_address' => 'contact',
        'social_tiktok' => 'social',
        'social_instagram' => 'social',
        'announcement_banner' => 'banner',
        'announcement_active' => 'banner',
        'footer_copyright' => 'footer',
    ];

    public function getAllSettings(): array
    {
        $stored = SiteSetting::query()->pluck('value', 'key')->toArray();

        $merged = self::DEFAULTS;
        foreach ($stored as $key => $value) {
            if (array_key_exists($key, $merged)) {
                $merged[$key] = $value ?? '';
            }
        }

        return [
            'site_name' => (string) $merged['site_name'],
            'site_tagline' => (string) $merged['site_tagline'],
            'hero_title' => (string) $merged['hero_title'],
            'hero_subtitle' => (string) $merged['hero_subtitle'],
            'contact_phone' => (string) $merged['contact_phone'],
            'contact_whatsapp' => (string) $merged['contact_whatsapp'],
            'contact_email' => (string) $merged['contact_email'],
            'contact_address' => (string) $merged['contact_address'],
            'social_tiktok' => (string) $merged['social_tiktok'],
            'social_instagram' => (string) $merged['social_instagram'],
            'announcement_banner' => (string) $merged['announcement_banner'],
            'announcement_active' => filter_var($merged['announcement_active'], FILTER_VALIDATE_BOOLEAN),
            'footer_copyright' => (string) $merged['footer_copyright'],
        ];
    }

    public function updateSettings(array $payload): array
    {
        DB::transaction(function () use ($payload): void {
            foreach ($payload as $key => $value) {
                if (! array_key_exists($key, self::DEFAULTS)) {
                    continue;
                }

                $normalizedValue = is_bool($value)
                    ? ($value ? 'true' : 'false')
                    : ($value !== null ? (string) $value : '');

                SiteSetting::query()->updateOrCreate(
                    ['key' => $key],
                    [
                        'value' => $normalizedValue,
                        'group' => self::KEY_GROUPS[$key] ?? 'general',
                    ]
                );
            }
        });

        return $this->getAllSettings();
    }
}

