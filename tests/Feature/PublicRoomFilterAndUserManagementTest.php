<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Property;
use App\Models\Room;
use App\Models\Tenancy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PublicRoomFilterAndUserManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Property $property;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::create([
            'name' => 'Admin Utama',
            'email' => 'admin.test@kosan.com',
            'phone' => '081299990001',
            'password' => Hash::make('Secret123!'),
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->property = Property::create([
            'name' => 'Kost Harmoni',
            'address' => 'Jl. Harmoni No. 1',
            'city' => 'Jakarta Barat',
            'owner_name' => 'Pemilik Harmoni',
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | TASK 1: Status Kamar Terisi Tidak Boleh Tampil di Web Publik
    |--------------------------------------------------------------------------
    */

    public function test_public_rooms_index_never_exposes_occupied_or_maintenance_rooms(): void
    {
        $roomKosong = Room::create([
            'property_id' => $this->property->id,
            'room_number' => '101',
            'name' => 'Kamar Kosong Melati',
            'type' => 'deluxe',
            'base_price' => 1500000,
            'status' => 'kosong',
        ]);

        $roomDipesan = Room::create([
            'property_id' => $this->property->id,
            'room_number' => '102',
            'name' => 'Kamar Dipesan Melati',
            'type' => 'standar',
            'base_price' => 1200000,
            'status' => 'dipesan',
        ]);

        $roomTerisi = Room::create([
            'property_id' => $this->property->id,
            'room_number' => '103',
            'name' => 'Kamar Terisi Melati',
            'type' => 'vip',
            'base_price' => 2000000,
            'status' => 'terisi',
        ]);

        $roomMaintenance = Room::create([
            'property_id' => $this->property->id,
            'room_number' => '104',
            'name' => 'Kamar Rusak Melati',
            'type' => 'deluxe',
            'base_price' => 1400000,
            'status' => 'maintenance',
        ]);

        // 1. Default request: hanya kamar kosong
        $resDefault = $this->getJson('/api/public/rooms');
        $resDefault->assertOk();
        $idsDefault = collect($resDefault->json('data'))->pluck('id')->all();
        $this->assertContains($roomKosong->id, $idsDefault);
        $this->assertNotContains($roomTerisi->id, $idsDefault);
        $this->assertNotContains($roomMaintenance->id, $idsDefault);

        // 2. Request status=all atau all=1: kamar terisi & maintenance TETAP dilarang
        $resAll = $this->getJson('/api/public/rooms?all=1');
        $resAll->assertOk();
        $idsAll = collect($resAll->json('data'))->pluck('id')->all();
        $this->assertContains($roomKosong->id, $idsAll);
        $this->assertContains($roomDipesan->id, $idsAll);
        $this->assertNotContains($roomTerisi->id, $idsAll);
        $this->assertNotContains($roomMaintenance->id, $idsAll);

        // 3. Request mencoba memaksa status=terisi: fallback ke filter aman atau tidak menampilkan terisi
        $resForceTerisi = $this->getJson('/api/public/rooms?status=terisi');
        $resForceTerisi->assertOk();
        $idsForce = collect($resForceTerisi->json('data'))->pluck('id')->all();
        $this->assertNotContains($roomTerisi->id, $idsForce);

        // 4. Detail endpoint /public/rooms/{id} untuk kamar terisi -> 404
        $resDetailTerisi = $this->getJson("/api/public/rooms/{$roomTerisi->id}");
        $resDetailTerisi->assertNotFound();

        // 5. Detail endpoint /public/rooms/{id} untuk kamar kosong -> 200
        $resDetailKosong = $this->getJson("/api/public/rooms/{$roomKosong->id}");
        $resDetailKosong->assertOk();

        // 6. Public Property detail rooms array tidak mengandung kamar terisi
        $resProperty = $this->getJson("/api/public/properties/{$this->property->id}");
        $resProperty->assertOk();
        $propRoomIds = collect($resProperty->json('data.rooms'))->pluck('id')->all();
        $this->assertContains($roomKosong->id, $propRoomIds);
        $this->assertNotContains($roomTerisi->id, $propRoomIds);
        $this->assertNotContains($roomMaintenance->id, $propRoomIds);
    }

    /*
    |--------------------------------------------------------------------------
    | TASK 2: Pengaturan User (CRUD, Validasi, Proteksi Keamanan)
    |--------------------------------------------------------------------------
    */

    public function test_admin_can_crud_users_with_security_guards(): void
    {
        // 1. Admin membuat akun pengguna baru (admin sekunder)
        $storeRes = $this->actingAs($this->admin, 'sanctum')->postJson('/api/admin/users', [
            'name' => 'Budi Staf',
            'email' => 'budi@kosan.com',
            'phone' => '081288887777',
            'role' => 'admin',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'is_active' => true,
        ]);

        $storeRes->assertCreated()
            ->assertJsonPath('data.name', 'Budi Staf')
            ->assertJsonPath('data.email', 'budi@kosan.com')
            ->assertJsonPath('data.role', 'admin')
            ->assertJsonPath('data.is_active', true);

        $newUserId = $storeRes->json('data.id');

        // 2. Index listing user dengan summary
        $indexRes = $this->actingAs($this->admin, 'sanctum')->getJson('/api/admin/users');
        $indexRes->assertOk()
            ->assertJsonStructure(['data', 'summary' => ['total', 'admins', 'tenants', 'inactive']]);
        $this->assertGreaterThanOrEqual(2, $indexRes->json('summary.admins'));

        // 3. Update data user
        $updateRes = $this->actingAs($this->admin, 'sanctum')->putJson("/api/admin/users/{$newUserId}", [
            'name' => 'Budi Staf Operasional',
            'phone' => '081288887778',
        ]);
        $updateRes->assertOk()
            ->assertJsonPath('data.name', 'Budi Staf Operasional')
            ->assertJsonPath('data.phone', '081288887778');

        // 4. Guard: Admin tidak boleh mengubah role akun sendiri atau menonaktifkan akun sendiri
        $selfRes = $this->actingAs($this->admin, 'sanctum')->putJson("/api/admin/users/{$this->admin->id}", [
            'role' => 'penyewa',
        ]);
        $selfRes->assertStatus(422);

        $selfDeactivateRes = $this->actingAs($this->admin, 'sanctum')->putJson("/api/admin/users/{$this->admin->id}", [
            'is_active' => false,
        ]);
        $selfDeactivateRes->assertStatus(422);

        // 5. Guard: Admin tidak boleh menghapus akun sendiri
        $deleteSelfRes = $this->actingAs($this->admin, 'sanctum')->deleteJson("/api/admin/users/{$this->admin->id}");
        $deleteSelfRes->assertStatus(422);

        // 6. Guard: Penyewa dengan sewa aktif tidak boleh dihapus
        $tenantUser = User::create([
            'name' => 'Penyewa Aktif',
            'email' => 'penyewa.aktif@gmail.com',
            'phone' => '081300001111',
            'password' => Hash::make('Password123!'),
            'role' => 'penyewa',
            'is_active' => true,
        ]);

        $room = Room::create([
            'property_id' => $this->property->id,
            'room_number' => '201',
            'name' => 'Kamar Sewa',
            'type' => 'standar',
            'base_price' => 1000000,
            'status' => 'terisi',
        ]);

        Tenancy::create([
            'room_id' => $room->id,
            'user_id' => $tenantUser->id,
            'tenant_name' => 'Penyewa Aktif',
            'tenant_phone' => '081300001111',
            'start_date' => '2026-11-01',
            'billing_due_day' => 1,
            'deposit_amount' => 500000,
            'deposit_status' => 'ditahan',
            'status' => 'aktif',
        ]);

        $deleteActiveTenantRes = $this->actingAs($this->admin, 'sanctum')->deleteJson("/api/admin/users/{$tenantUser->id}");
        $deleteActiveTenantRes->assertStatus(422);

        // 7. Berhasil hapus staf admin kedua
        $deleteStafRes = $this->actingAs($this->admin, 'sanctum')->deleteJson("/api/admin/users/{$newUserId}");
        $deleteStafRes->assertOk();
    }

    public function test_inactive_users_are_forbidden_from_logging_in(): void
    {
        $inactiveUser = User::create([
            'name' => 'User Nonaktif',
            'email' => 'nonaktif@kosan.com',
            'phone' => '081233334444',
            'password' => Hash::make('Password123!'),
            'role' => 'admin',
            'is_active' => false,
        ]);

        $loginRes = $this->postJson('/api/login', [
            'email' => 'nonaktif@kosan.com',
            'password' => 'Password123!',
        ]);

        $loginRes->assertStatus(422)
            ->assertJsonValidationErrors(['email']);
    }

    /*
    |--------------------------------------------------------------------------
    | TASK 3: CMS Portal Web Komplit (Schema, List Items, Upload Gambar)
    |--------------------------------------------------------------------------
    */

    public function test_cms_portal_web_schema_and_image_upload(): void
    {
        Storage::fake('public');

        // 1. Ambil pengaturan awal portal
        $getRes = $this->getJson('/api/public/site-settings');
        $getRes->assertOk()
            ->assertJsonPath('data.site_name', 'KosanKu')
            ->assertJsonPath('data.hero_badge', 'Sistem Sewa Digital Modern & Transparan');

        // 2. Update konten komprehensif termasuk fitur JSON & stats
        $updateRes = $this->actingAs($this->admin, 'sanctum')->putJson('/api/admin/site-settings', [
            'site_name' => 'KosanKu Premium Living',
            'site_tagline' => 'Hunian Eksklusif Mahasiswa & Profesional',
            'hero_title' => 'Tinggal Nyaman & Produktif',
            'hero_highlight' => 'Kosan Idaman Generasi Modern.',
            'hero_subtitle' => 'Fasilitas premium dengan lokasi super strategis dan dukungan penuh pengelola 24/7.',
            'hero_cta_primary' => 'Cek Kamar Tersedia',
            'features' => [
                [
                    'icon' => 'wifi',
                    'title' => 'WiFi Fiber 200 Mbps',
                    'desc' => 'Koneksi ultra stabil untuk kerja dan gaming tanpa lag.',
                ],
                [
                    'icon' => 'shield',
                    'title' => 'Smart Card Lock & CCTV',
                    'desc' => 'Akses kartu pintar per pintu kamar serta pengawasan 24 jam.',
                ],
            ],
            'hero_stats' => [
                ['value' => '99.8%', 'label' => 'Kepuasan Penghuni'],
                ['value' => '15 Mnt', 'label' => 'Respon Aduan'],
            ],
            'contact_whatsapp' => '6281122334455',
            'contact_wa_message' => 'Halo Admin KosanKu, saya ingin tanya ketersediaan kamar.',
            'announcement_active' => true,
            'announcement_banner' => 'Diskon Awal Tahun 15% untuk sewa minimal 6 bulan!',
        ]);

        $updateRes->assertOk()
            ->assertJsonPath('data.site_name', 'KosanKu Premium Living')
            ->assertJsonPath('data.hero_highlight', 'Kosan Idaman Generasi Modern.')
            ->assertJsonPath('data.features.0.title', 'WiFi Fiber 200 Mbps')
            ->assertJsonPath('data.hero_stats.0.value', '99.8%');

        // 3. Upload gambar hero
        $heroImage = UploadedFile::fake()->image('hero-banner.jpg', 1200, 800);
        $uploadRes = $this->actingAs($this->admin, 'sanctum')->postJson('/api/admin/site-settings/images/hero_image', [
            'image' => $heroImage,
        ]);

        $uploadRes->assertOk();
        $this->assertNotEmpty($uploadRes->json('data.hero_image'));

        // 4. Hapus gambar hero (kembali ke default kosong)
        $delImgRes = $this->actingAs($this->admin, 'sanctum')->deleteJson('/api/admin/site-settings/images/hero_image');
        $delImgRes->assertOk()
            ->assertJsonPath('data.hero_image', '');
    }
}

