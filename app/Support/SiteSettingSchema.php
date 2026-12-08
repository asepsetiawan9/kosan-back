<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Single source of truth untuk seluruh konten CMS Portal Web.
 *
 * Setiap key memiliki: tipe (string|text|bool|url|email|image|list), grup, default & aturan validasi.
 * Menambah konten baru cukup dengan menambah entri di DEFINITIONS (tanpa migrasi).
 */
final class SiteSettingSchema
{
    public const TYPE_STRING = 'string';
    public const TYPE_BOOL = 'bool';
    public const TYPE_URL = 'url';
    public const TYPE_EMAIL = 'email';
    public const TYPE_IMAGE = 'image';
    public const TYPE_LIST = 'list';

    public const IMAGE_KEYS = ['site_logo', 'hero_image'];

    public const FEATURE_ICONS = [
        'wifi', 'shield', 'wind', 'coffee', 'car', 'bed', 'bath', 'tv', 'key',
        'sparkles', 'map-pin', 'utensils', 'shirt', 'zap', 'droplets', 'camera',
        'building', 'heart', 'clock', 'users',
    ];

    private const DEFAULT_FEATURES = [
        ['icon' => 'wifi', 'title' => 'High-Speed Wi-Fi', 'desc' => 'Internet fiber optic cepat & stabil untuk bekerja (WFH) dan hiburan tanpa kendala.'],
        ['icon' => 'shield', 'title' => 'Keamanan 24/7 & CCTV', 'desc' => 'Akses lingkungan terjamin dengan pengawasan CCTV berkala dan gerbang aman.'],
        ['icon' => 'wind', 'title' => 'Full AC & Sirkulasi Segar', 'desc' => 'Setiap unit dilengkapi pendingin ruangan hemat energi dan ventilasi asri.'],
        ['icon' => 'coffee', 'title' => 'Dapur & Ruang Santai', 'desc' => 'Fasilitas dapur bersama bersih, dispenser air minum, dan area komunal yang nyaman.'],
    ];

    private const DEFAULT_HERO_STATS = [
        ['value' => '100%', 'label' => 'Bebas Calo / Agen'],
        ['value' => '24 Jam', 'label' => 'Layanan Tanggap'],
        ['value' => 'Resmi', 'label' => 'Kontrak Sewa Digital'],
    ];

    private const DEFAULT_ASSURANCES = [
        'Survei lokasi langsung didampingi penjaga kos',
        'Perjanjian sewa digital sah & transparan',
        'Pembayaran aman dengan multi-metode',
    ];

    /**
     * @return array<string, array{type: string, group: string, default: mixed, max?: int}>
     */
    public static function definitions(): array
    {
        return [
            // Identitas & SEO
            'site_name' => self::str('general', 'KosanKu', 100),
            'site_tagline' => self::str('general', 'Sistem Informasi Manajemen Hunian & Kos-kosan Modern', 255),
            'brand_subtitle' => self::str('general', 'ANUGRAH GROUP CIKARANG', 60),
            'site_logo' => ['type' => self::TYPE_IMAGE, 'group' => 'general', 'default' => ''],
            'meta_title' => self::str('seo', 'KosanKu — Hunian Kos Nyaman & Modern', 70),
            'meta_description' => self::str('seo', 'Temukan kos nyaman dengan fasilitas lengkap, lokasi strategis, dan proses sewa digital yang transparan.', 170),

            // Hero Beranda
            'hero_badge' => self::str('hero', 'Sistem Sewa Digital Modern & Transparan', 80),
            'hero_title' => self::str('hero', 'Temukan Kos Nyaman,', 120),
            'hero_highlight' => self::str('hero', 'Hunian Idaman Anda.', 120),
            'hero_subtitle' => self::str('hero', 'Hunian kos bersih, fasilitas komplit, dan lokasi strategis di berbagai cabang terbaik kami.', 500),
            'hero_image' => ['type' => self::TYPE_IMAGE, 'group' => 'hero', 'default' => ''],
            'hero_cta_primary' => self::str('hero', 'Jelajahi Pilihan Properti', 40),
            'hero_cta_secondary' => self::str('hero', 'Fasilitas Unggulan', 40),
            'hero_stats' => ['type' => self::TYPE_LIST, 'group' => 'hero', 'default' => self::DEFAULT_HERO_STATS, 'max' => 4],
            'hero_card_active' => ['type' => self::TYPE_BOOL, 'group' => 'hero', 'default' => true],
            'hero_card_label' => self::str('hero', 'Paling Favorit', 30),
            'hero_card_title' => self::str('hero', 'Deluxe King Comfort', 60),
            'hero_card_desc' => self::str('hero', 'AC • Kasur Queen • WiFi 100 Mbps', 100),
            'hero_card_price' => self::str('hero', 'Rp 1,75 Jt', 30),

            // Section Beranda
            'properties_badge' => self::str('sections', 'Gedung & Lokasi', 40),
            'properties_title' => self::str('sections', 'Pilihan Properti Hunian Kami', 120),
            'properties_subtitle' => self::str('sections', 'Temukan kosan strategis di lokasi idaman Anda dengan fasilitas unggulan dan suasana kondusif.', 300),
            'video_badge' => self::str('sections', 'Virtual Tour Interaktif', 40),
            'video_title' => self::str('sections', 'Rasakan Suasana Hunian Sebelum Berkunjung', 120),
            'video_subtitle' => self::str('sections', 'Lihat langsung tata ruang kamar, area komunal, lorong, dan fasilitas pendukung melalui video tur beresolusi tinggi kami.', 300),
            'features_badge' => self::str('sections', 'Kenyamanan Utama', 40),
            'features_title' => self::str('sections', 'Fasilitas Terbaik untuk Pengalaman Tinggal Maksimal', 120),
            'features_subtitle' => self::str('sections', 'Setiap aspek hunian dirawat secara profesional agar Anda merasa betah layaknya di rumah sendiri.', 300),
            'features' => ['type' => self::TYPE_LIST, 'group' => 'sections', 'default' => self::DEFAULT_FEATURES, 'max' => 8],
            'complaint_section_active' => ['type' => self::TYPE_BOOL, 'group' => 'sections', 'default' => true],
            'contact_badge' => self::str('sections', 'Lokasi Sangat Strategis', 40),
            'contact_title' => self::str('sections', 'Punya Pertanyaan atau Ingin Survei Kamar?', 120),
            'contact_subtitle' => self::str('sections', 'Pengelola kami siap membantu menjawab pertanyaan seputar ketersediaan kamar, survei lokasi langsung, atau tata tertib kos.', 300),
            'contact_cta_label' => self::str('sections', 'Chat WhatsApp Pengelola', 40),
            'property_assurances' => ['type' => self::TYPE_LIST, 'group' => 'sections', 'default' => self::DEFAULT_ASSURANCES, 'max' => 6],

            // Kontak
            'contact_phone' => self::str('contact', '0812-3456-7890', 50),
            'contact_whatsapp' => self::str('contact', '6281234567890', 20),
            'contact_wa_message' => self::str('contact', 'Halo Pengelola, saya tertarik dengan kamar kos.', 300),
            'contact_email' => ['type' => self::TYPE_EMAIL, 'group' => 'contact', 'default' => 'admin@kosanku.id', 'max' => 150],
            'contact_address' => self::str('contact', 'Jl. Sudirman No. 123, Jakarta Selatan', 500),

            // Rekening Pembayaran & Penagihan Default ({{no_rekening}})
            'billing_bank_name' => self::str('billing', 'BCA', 60),
            'billing_bank_account_number' => self::str('billing', '', 60),
            'billing_bank_account_holder' => self::str('billing', 'Pengelola Kos', 100),

            // Sosial Media
            'social_tiktok' => self::url('https://www.tiktok.com/@kosanku.official'),
            'social_instagram' => self::url('https://www.instagram.com/kosanku.official'),
            'social_facebook' => self::url(''),
            'social_youtube' => self::url(''),

            // Banner & Footer
            'announcement_banner' => self::str('banner', '', 500),
            'announcement_active' => ['type' => self::TYPE_BOOL, 'group' => 'banner', 'default' => false],
            'footer_description' => self::str('footer', 'Hunian kos dan kontrakan modern dengan fasilitas lengkap, lingkungan aman, serta sistem manajemen terintegrasi digital untuk kenyamanan terbaik Anda.', 500),
            'footer_trust_text' => self::str('footer', 'Penyewaan Aman & Terverifikasi Langsung oleh Pemilik', 120),
            'footer_copyright' => self::str('footer', '© 2026 KosanKu. Hak Cipta Dilindungi.', 255),
        ];
    }

    /**
     * Aturan validasi untuk update teks/list (gambar via endpoint upload terpisah).
     *
     * @return array<string, array<int, mixed>>
     */
    public static function validationRules(): array
    {
        $rules = [];

        foreach (self::definitions() as $key => $def) {
            $max = $def['max'] ?? 255;

            match ($def['type']) {
                self::TYPE_STRING => $rules[$key] = ['sometimes', 'nullable', 'string', "max:{$max}"],
                self::TYPE_EMAIL => $rules[$key] = ['sometimes', 'nullable', 'email:rfc', "max:{$max}"],
                self::TYPE_URL => $rules[$key] = ['sometimes', 'nullable', 'url:http,https', 'max:500'],
                self::TYPE_BOOL => $rules[$key] = ['sometimes', 'boolean'],
                self::TYPE_LIST => $rules[$key] = ['sometimes', 'array', "max:{$max}"],
                default => null,
            };
        }

        return array_merge($rules, self::listItemRules());
    }

    /**
     * @return array<string, array<int, string>>
     */
    private static function listItemRules(): array
    {
        return [
            'hero_stats.*.value' => ['required', 'string', 'max:20'],
            'hero_stats.*.label' => ['required', 'string', 'max:40'],
            'features.*.icon' => ['required', 'string', 'in:' . implode(',', self::FEATURE_ICONS)],
            'features.*.title' => ['required', 'string', 'max:60'],
            'features.*.desc' => ['required', 'string', 'max:200'],
            'property_assurances.*' => ['required', 'string', 'max:100'],
        ];
    }

    public static function has(string $key): bool
    {
        return array_key_exists($key, self::definitions());
    }

    /**
     * @return array{type: string, group: string, default: string, max: int}
     */
    private static function str(string $group, string $default, int $max): array
    {
        return ['type' => self::TYPE_STRING, 'group' => $group, 'default' => $default, 'max' => $max];
    }

    /**
     * @return array{type: string, group: string, default: string}
     */
    private static function url(string $default): array
    {
        return ['type' => self::TYPE_URL, 'group' => 'social', 'default' => $default];
    }
}

