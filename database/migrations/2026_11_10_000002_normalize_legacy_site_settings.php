<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * CMS v2: hero kini terdiri dari judul + highlight. Nilai bawaan lama yang tersimpan apa adanya
 * dihapus agar fallback ke default baru (tidak menimpa teks kustom buatan admin).
 */
return new class extends Migration
{
    private const LEGACY_DEFAULTS = [
        'hero_title' => 'Temukan Hunian Nyaman & Modern Impian Anda',
        'hero_subtitle' => 'Pilihan kos eksklusif dengan fasilitas lengkap, pengelolaan profesional, dan proses pemesanan transparan.',
    ];

    public function up(): void
    {
        foreach (self::LEGACY_DEFAULTS as $key => $legacyValue) {
            DB::table('site_settings')->where('key', $key)->where('value', $legacyValue)->delete();
        }

        Cache::forget('site_settings.v2');
    }

    public function down(): void
    {
        // Tidak perlu dikembalikan: nilai default lama tetap tersedia via fallback schema.
    }
};

