<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Phase5BacklogWebPortalAndTiktokTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin']);
    }

    public function test_can_manage_site_settings_and_property_tiktok_url(): void
    {
        // 1. Get default site settings publicly
        $publicRes = $this->getJson('/api/public/site-settings');
        $publicRes->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.site_name', 'KosanKu');

        // 2. Admin updates site settings including TikTok link & Hero CMS
        $updateRes = $this->actingAs($this->admin, 'sanctum')->putJson('/api/admin/site-settings', [
            'site_name' => 'KosanKu Residence',
            'hero_title' => 'Hunian Eksklusif Pusat Kota',
            'social_tiktok' => 'https://www.tiktok.com/@kosankuresidence',
            'announcement_banner' => 'Promo Diskon 10% Bulan Ini!',
            'announcement_active' => true,
        ]);

        $updateRes->assertOk()
            ->assertJsonPath('data.site_name', 'KosanKu Residence')
            ->assertJsonPath('data.hero_title', 'Hunian Eksklusif Pusat Kota')
            ->assertJsonPath('data.social_tiktok', 'https://www.tiktok.com/@kosankuresidence')
            ->assertJsonPath('data.announcement_active', true);

        // 3. Create Property with TikTok URL
        $propRes = $this->actingAs($this->admin, 'sanctum')->postJson('/api/admin/properties', [
            'name' => 'Kosan Melati Indah',
            'address' => 'Jl. Melati No. 10',
            'city' => 'Bandung',
            'owner_name' => 'H. Sulaiman',
            'tiktok_url' => 'https://www.tiktok.com/@kosanmelati/video/1234567890',
        ]);

        $propRes->assertCreated()
            ->assertJsonPath('data.tiktok_url', 'https://www.tiktok.com/@kosanmelati/video/1234567890');

        $propertyId = $propRes->json('data.id');

        // 4. Verify public property endpoint returns tiktok_url
        $publicPropRes = $this->getJson("/api/public/properties/{$propertyId}");
        $publicPropRes->assertOk()
            ->assertJsonPath('data.tiktok_url', 'https://www.tiktok.com/@kosanmelati/video/1234567890');
    }
}

