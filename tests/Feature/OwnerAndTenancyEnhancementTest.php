<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Owner;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OwnerAndTenancyEnhancementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'role' => 'admin',
            'is_active' => true,
        ]);
    }

    public function test_admin_can_create_and_update_owner_with_npwp_and_address(): void
    {
        $response = $this->actingAs($this->admin, 'sanctum')->postJson('/api/admin/owners', [
            'name' => 'Budi Pemilik',
            'phone' => '08123456789',
            'email' => 'budi.owner@example.com',
            'npwp' => '12.345.678.9-012.000',
            'address' => 'Jl. Merdeka No. 10, Bandung',
            'is_active' => true,
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.npwp', '12.345.678.9-012.000')
            ->assertJsonPath('data.address', 'Jl. Merdeka No. 10, Bandung');

        $ownerId = $response->json('data.id');

        $updateResponse = $this->actingAs($this->admin, 'sanctum')->putJson("/api/admin/owners/{$ownerId}", [
            'name' => 'Budi Pemilik Updated',
            'npwp' => '98.765.432.1-098.000',
            'address' => 'Jl. Sudirman No. 20, Jakarta',
        ]);

        $updateResponse->assertStatus(200)
            ->assertJsonPath('data.npwp', '98.765.432.1-098.000')
            ->assertJsonPath('data.address', 'Jl. Sudirman No. 20, Jakarta');
    }

    public function test_admin_can_register_tenancy_with_optional_deposit_details_document_then_checkout_and_delete(): void
    {
        Storage::fake('local');

        $room = Room::create([
            'room_number' => 'A-101',
            'name' => 'Kamar A-101',
            'type' => 'standar',
            'base_price' => 1200000,
            'status' => 'kosong',
        ]);

        $file = UploadedFile::fake()->image('ktp-penyewa.jpg', 400, 300);

        $registerResponse = $this->actingAs($this->admin, 'sanctum')->post('/api/admin/tenancies', [
            'room_id' => $room->id,
            'tenant_name' => 'Andi Penyewa',
            'tenant_phone' => '081299998888',
            'tenant_nik' => '3273010101990001',
            'tenant_birth_date' => '1999-01-01',
            'tenant_address' => 'Jl. Kebon Jeruk No. 5, Jakarta Barat',
            'tenant_occupation' => 'Karyawan Swasta',
            'tenant_workplace' => 'PT Teknologi Nusantara',
            'document_type' => 'ktp',
            'document' => $file,
            'start_date' => '2026-12-01',
            'billing_due_day' => 5,
            'create_first_invoice' => '1',
        ], ['Accept' => 'application/json']);

        $registerResponse->assertStatus(201)
            ->assertJsonPath('data.tenant_nik', '3273010101990001')
            ->assertJsonPath('data.tenant_birth_date', '1999-01-01')
            ->assertJsonPath('data.tenant_address', 'Jl. Kebon Jeruk No. 5, Jakarta Barat')
            ->assertJsonPath('data.tenant_occupation', 'Karyawan Swasta')
            ->assertJsonPath('data.tenant_workplace', 'PT Teknologi Nusantara')
            ->assertJsonPath('data.deposit_amount', 0);

        $tenancyId = $registerResponse->json('data.id');
        $documentUrl = $registerResponse->json('data.document_url');
        $this->assertNotEmpty($documentUrl);

        // Verify signed document stream works
        $streamResponse = $this->get($documentUrl);
        $streamResponse->assertStatus(200);

        // Verify edit/update tenancy works (including room transfer to another kosong room)
        $newRoom = Room::create([
            'room_number' => 'A-102',
            'name' => 'Kamar A-102',
            'type' => 'deluxe',
            'status' => 'kosong',
            'base_price' => 1750000,
        ]);

        $updateResponse = $this->actingAs($this->admin, 'sanctum')->putJson("/api/admin/tenancies/{$tenancyId}", [
            'room_id' => $newRoom->id,
            'tenant_name' => 'Rina Kartika Updated',
            'tenant_phone' => '6281234567891',
            'tenant_nik' => '3273010101990002',
            'tenant_occupation' => 'Product Manager',
            'start_date' => '2026-12-01',
            'billing_due_day' => 10,
            'deposit_amount' => 500000,
        ]);

        $updateResponse->assertStatus(200)
            ->assertJsonPath('data.tenant_name', 'Rina Kartika Updated')
            ->assertJsonPath('data.billing_due_day', 10)
            ->assertJsonPath('data.room_id', $newRoom->id);

        $this->assertEquals('kosong', $room->fresh()->status);
        $this->assertEquals('terisi', $newRoom->fresh()->status);

        // Verify checkout works
        $checkoutResponse = $this->actingAs($this->admin, 'sanctum')->postJson("/api/admin/tenancies/{$tenancyId}/checkout", [
            'checkout_date' => '2026-12-11',
            'deposit_deduction' => 0,
            'next_room_status' => 'kosong',
        ]);

        $checkoutResponse->assertStatus(200)
            ->assertJsonPath('data.status', 'selesai');

        $this->assertEquals('kosong', $newRoom->fresh()->status);

        // Verify delete works after checkout
        $deleteResponse = $this->actingAs($this->admin, 'sanctum')->deleteJson("/api/admin/tenancies/{$tenancyId}");
        $deleteResponse->assertStatus(200);

        $this->assertSoftDeleted('tenancies', ['id' => $tenancyId]);
    }
}
