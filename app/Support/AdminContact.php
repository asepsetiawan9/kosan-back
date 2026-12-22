<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\SiteSetting;
use App\Models\User;
use App\Services\SiteSettingService;

final class AdminContact
{
    /**
     * Resolve administrator WhatsApp notification target cleanly without dummy hardcodes.
     */
    public static function whatsappNumber(): string
    {
        $configured = trim((string) config('services.whatsapp.admin_notify_number', ''));
        if ($configured !== '') {
            return $configured;
        }

        $storedSetting = trim((string) (SiteSetting::query()->where('key', 'contact_whatsapp')->value('value') ?? ''));
        if ($storedSetting !== '') {
            return $storedSetting;
        }

        $admin = User::query()
            ->where('role', User::ROLE_ADMIN)
            ->where('is_active', true)
            ->where(function ($q) {
                $q->where(function ($w) {
                    $w->whereNotNull('wa_number')->where('wa_number', '!=', '');
                })->orWhere(function ($p) {
                    $p->whereNotNull('phone')->where('phone', '!=', '');
                });
            })
            ->orderBy('created_at', 'asc')
            ->first();

        if ($admin) {
            $adminPhone = trim((string) ($admin->wa_number ?: $admin->phone));
            if ($adminPhone !== '') {
                return $adminPhone;
            }
        }

        $settings = app(SiteSettingService::class)->getAllSettings();

        return trim((string) ($settings['contact_whatsapp'] ?? ''));
    }
}
