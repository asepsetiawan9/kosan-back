<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\SiteSetting;
use App\Support\SiteSettingSchema;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

class SiteSettingService
{
    private const CACHE_KEY = 'site_settings.v2';
    private const CACHE_TTL_SECONDS = 3600;
    private const MEDIA_DIRECTORY = 'site-media';
    private const DISK = 'public';

    /**
     * Seluruh pengaturan CMS (sudah di-cast & digabung dengan default). Di-cache karena dibaca setiap halaman publik.
     */
    public function getAllSettings(): array
    {
        return Cache::remember(self::CACHE_KEY, self::CACHE_TTL_SECONDS, fn (): array => $this->buildSettings());
    }

    public function updateSettings(array $payload): array
    {
        $definitions = SiteSettingSchema::definitions();

        DB::transaction(function () use ($payload, $definitions): void {
            foreach ($payload as $key => $value) {
                $def = $definitions[$key] ?? null;
                if ($def === null || $def['type'] === SiteSettingSchema::TYPE_IMAGE) {
                    continue;
                }

                $this->persist($key, $this->serialize($def['type'], $value), $def['group']);
            }
        });

        return $this->refresh();
    }

    public function uploadImage(string $key, UploadedFile $file): array
    {
        $this->assertImageKey($key);

        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension());
        $fileName = sprintf('%s-%s.%s', $key, Str::lower(Str::random(16)), $extension);
        $path = Storage::disk(self::DISK)->putFileAs(self::MEDIA_DIRECTORY, $file, $fileName);

        $previousPath = $this->storedValue($key);
        $this->persist($key, (string) $path, SiteSettingSchema::definitions()[$key]['group']);
        $this->deleteFile($previousPath);

        return $this->refresh();
    }

    public function deleteImage(string $key): array
    {
        $this->assertImageKey($key);

        $this->deleteFile($this->storedValue($key));
        SiteSetting::query()->where('key', $key)->delete();

        return $this->refresh();
    }

    private function buildSettings(): array
    {
        $stored = SiteSetting::query()->pluck('value', 'key')->toArray();
        $result = [];

        foreach (SiteSettingSchema::definitions() as $key => $def) {
            $raw = array_key_exists($key, $stored) ? $stored[$key] : null;
            $result[$key] = $this->cast($def, $raw);
        }

        return $result;
    }

    private function cast(array $def, ?string $raw): mixed
    {
        return match ($def['type']) {
            SiteSettingSchema::TYPE_BOOL => $raw === null
                ? (bool) $def['default']
                : filter_var($raw, FILTER_VALIDATE_BOOLEAN),
            SiteSettingSchema::TYPE_LIST => $this->decodeList($raw, $def['default']),
            SiteSettingSchema::TYPE_IMAGE => $raw ? Storage::disk(self::DISK)->url($raw) : '',
            default => $raw === null ? (string) $def['default'] : $raw,
        };
    }

    private function decodeList(?string $raw, array $default): array
    {
        if ($raw === null) {
            return $default;
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? array_values($decoded) : $default;
    }

    private function serialize(string $type, mixed $value): string
    {
        return match ($type) {
            SiteSettingSchema::TYPE_BOOL => filter_var($value, FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false',
            SiteSettingSchema::TYPE_LIST => (string) json_encode(
                array_values(is_array($value) ? $value : []),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            ),
            default => $value !== null ? trim((string) $value) : '',
        };
    }

    private function persist(string $key, string $value, string $group): void
    {
        SiteSetting::query()->updateOrCreate(['key' => $key], ['value' => $value, 'group' => $group]);
    }

    private function storedValue(string $key): ?string
    {
        $value = SiteSetting::query()->where('key', $key)->value('value');

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function deleteFile(?string $path): void
    {
        // Hanya hapus file milik direktori CMS untuk mencegah path traversal / penghapusan file lain.
        if ($path === null || ! str_starts_with($path, self::MEDIA_DIRECTORY . '/') || str_contains($path, '..')) {
            return;
        }

        Storage::disk(self::DISK)->delete($path);
    }

    private function assertImageKey(string $key): void
    {
        if (! in_array($key, SiteSettingSchema::IMAGE_KEYS, true)) {
            throw new InvalidArgumentException("Key gambar CMS tidak valid: {$key}");
        }
    }

    private function refresh(): array
    {
        Cache::forget(self::CACHE_KEY);

        return $this->getAllSettings();
    }
}
