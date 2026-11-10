<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Support\SiteSettingSchema;
use Illuminate\Foundation\Http\FormRequest;

class UpdateSiteSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && $this->user()->isAdmin();
    }

    public function rules(): array
    {
        return SiteSettingSchema::validationRules();
    }

    public function messages(): array
    {
        return [
            'features.*.icon.in' => 'Ikon fasilitas tidak dikenali.',
            'features.max' => 'Maksimal 8 kartu fasilitas unggulan.',
            'hero_stats.max' => 'Maksimal 4 statistik hero.',
            'property_assurances.max' => 'Maksimal 6 poin jaminan properti.',
            '*.url' => 'Tautan harus berupa URL valid yang diawali http:// atau https://.',
        ];
    }
}

