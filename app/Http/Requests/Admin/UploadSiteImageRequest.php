<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class UploadSiteImageRequest extends FormRequest
{
    private const MAX_KB = [
        'site_logo' => 1024,
        'hero_image' => 4096,
    ];

    public function authorize(): bool
    {
        return $this->user() !== null && $this->user()->isAdmin();
    }

    public function rules(): array
    {
        $maxKb = self::MAX_KB[(string) $this->route('key')] ?? 1024;

        // SVG sengaja tidak diizinkan (berpotensi membawa script / XSS).
        return [
            'image' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', "max:{$maxKb}", 'dimensions:min_width=64,min_height=64,max_width=6000,max_height=6000'],
        ];
    }

    public function messages(): array
    {
        return [
            'image.required' => 'Silakan pilih file gambar.',
            'image.mimes' => 'Format gambar harus JPG, PNG, atau WEBP.',
            'image.max' => 'Ukuran gambar melebihi batas yang diizinkan.',
            'image.dimensions' => 'Dimensi gambar minimal 64px dan maksimal 6000px.',
        ];
    }
}

