<?php

declare(strict_types=1);

namespace App\Support;

final class FilenameSanitizer
{
    /**
     * Sanitize a filename for safe use in Content-Disposition headers.
     */
    public static function safeFilename(?string $filename, string $fallback = 'file'): string
    {
        $normalized = str_replace('\\', '/', (string) $filename);
        $base = basename($normalized);
        $clean = preg_replace('/[\r\n"\'\\\\\/<>:;*?|\x00-\x1F\x7F]+/', '_', $base) ?? '';
        $clean = trim($clean, " .\t");

        return $clean !== '' ? $clean : $fallback;
    }
}
