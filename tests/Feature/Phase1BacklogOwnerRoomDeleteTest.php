<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Invoice;
use App\Models\Owner;
use App\Models\Room;
use App\Models\Tenancy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Phase1BacklogOwnerRoomDeleteTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::create([
            'name' => 'Admin Test',
            'email' => 'admin@test.com',
            'password' => Hash::make('password123'),
            'role' => 'admin',
        ]);
    }

    public function test_admin_can_crud_owners_and_cannot_delete_owner_with_rooms(): void
    {
        // Create Owner
        $createRes = $this->actingAs($this->admin, 'sanctum')->postJson('/api/admin/owners', [
            'name' => 'H. Ahmad Kosan',
            'phone' => '081234567890',
            'email' => 'ahmad@owner.com',
            'bank_name' => 'BCA',
            'bank_account_number' => '1234567890',
            'bank_account_holder' => 'H. Ahmad Kosan',
        ]);

        $createRes->assertStatus(201)
            ->assertJsonPath('data.name', 'H. Ahmad Kosan');

        $ownerId = $createRes->json('data.id');

        // Assign room to owner
        $roomRes = $this->actingAs($this->admin, 'sanctum')->postJson('/api/admin/rooms', [
            'owner_id' => $ownerId,
            'room_number' => 'A-101',
            'name' => 'Kamar A-101',
            'type' => 'deluxe',
            'base_price' => 1500000,
        ]);

        $roomRes->assertStatus(201)
            ->assertJsonPath('data.owner_id', $ownerId)
            ->assertJsonPath('data.owner.name', 'H. Ahmad Kosan');

        $roomId = $roomRes->json('data.id');

        // Cannot delete owner while room is assigned
        $delFail = $this->actingAs($this->admin, 'sanctum')->deleteJson("/api/admin/owners/{$ownerId}");
        $delFail->assertStatus(422);

        // Detach owner from room, then delete owner succeeds
        $this->actingAs($this->admin, 'sanctum')->putJson("/api/admin/rooms/{$roomId}", [
            'owner_id' => null,
        ])->assertStatus(200);

        $this->actingAs($this->admin, 'sanctum')->deleteJson("/api/admin/owners/{$ownerId}")
            ->assertStatus(200);

        $this->assertSoftDeleted('owners', ['id' => $ownerId]);
    }

    public function test_occupied_room_cannot_be_manually_changed_to_kosong_or_deleted(): void
    {
        $room = Room::create([
            'room_number' => 'B-201',
            'name' => 'Kamar B-201',
            'type' => 'standar',
            'base_price' => 1200000,
            'status' => 'kosong',
        ]);

        // Register active tenancy
        $tenancyRes = $this->actingAs($this->admin, 'sanctum')->postJson('/api/admin/tenancies', [
            'room_id' => $room->id,
            'tenant_name' => 'Rudi Hartono',
            'tenant_phone' => '081122334455',
            'start_date' => '2026-11-01',
            'billing_due_day' => 1,
            'deposit_amount' => 500000,
            'create_first_invoice' => false,
        ]);
        $tenancyRes->assertStatus(201);

        // Cannot manually change status to kosong while active tenancy exists
        $this->actingAs($this->admin, 'sanctum')->putJson("/api/admin/rooms/{$room->id}", [
            'status' => 'kosong',
        ])->assertStatus(422);

        // Cannot delete occupied room
        $this->actingAs($this->admin, 'sanctum')->deleteJson("/api/admin/rooms/{$room->id}")
            ->assertStatus(422);
    }

    public function test_soft_delete_rules_for_bookings_invoices_and_tenancies(): void
    {
        $room = Room::create([
            'room_number' => 'C-301',
            'name' => 'Kamar C-301',
            'type' => 'vip',
            'base_price' => 2000000,
            'status' => 'kosong',
        ]);

        // 1. Booking delete rules
        $pendingBooking = Booking::create([
            'room_id' => $room->id,
            'name' => 'Calon 1',
            'phone' => '081200001111',
            'ktp_file' => 'private/ktp/dummy.jpg',
            'requested_move_in' => '2026-11-10',
            'status' => 'menunggu',
            'expires_at' => now()->addDays(3),
        ]);

        $approvedBooking = Booking::create([
            'room_id' => $room->id,
            'name' => 'Calon 2',
            'phone' => '081200002222',
            'ktp_file' => 'private/ktp/dummy2.jpg',
            'requested_move_in' => '2026-11-10',
            'status' => 'disetujui',
            'expires_at' => now()->addDays(3),
        ]);

        $this->actingAs($this->admin, 'sanctum')->deleteJson("/api/admin/bookings/{$pendingBooking->id}")
            ->assertStatus(200);
        $this->assertSoftDeleted('bookings', ['id' => $pendingBooking->id]);

        $this->actingAs($this->admin, 'sanctum')->deleteJson("/api/admin/bookings/{$approvedBooking->id}")
            ->assertStatus(422);

        // 2. Tenancy & Invoice delete rules
        $tenancy = Tenancy::create([
            'room_id' => $room->id,
            'tenant_name' => 'Penyewa Aktif',
            'tenant_phone' => '081399998888',
            'start_date' => '2026-11-01',
            'billing_due_day' => 1,
            'deposit_amount' => 500000,
            'deposit_status' => 'ditahan',
            'status' => 'aktif',
        ]);

        $unpaidInvoice = Invoice::create([
            'tenancy_id' => $tenancy->id,
            'invoice_number' => 'INV-202611-0001-AAA',
            'period' => '2026-11',
            'total_amount' => 2000000,
            'paid_amount' => 0,
            'status' => 'belum_bayar',
            'due_date' => '2026-11-05',
        ]);

        $paidInvoice = Invoice::create([
            'tenancy_id' => $tenancy->id,
            'invoice_number' => 'INV-202611-0002-BBB',
            'period' => '2026-11',
            'total_amount' => 2000000,
            'paid_amount' => 2000000,
            'status' => 'lunas',
            'due_date' => '2026-11-05',
        ]);

        // Unpaid invoice can be soft-deleted
        $this->actingAs($this->admin, 'sanctum')->deleteJson("/api/admin/invoices/{$unpaidInvoice->id}")
            ->assertStatus(200);
        $this->assertSoftDeleted('invoices', ['id' => $unpaidInvoice->id]);

        // Paid invoice cannot be deleted
        $this->actingAs($this->admin, 'sanctum')->deleteJson("/api/admin/invoices/{$paidInvoice->id}")
            ->assertStatus(422);

        // Active tenancy cannot be deleted
        $this->actingAs($this->admin, 'sanctum')->deleteJson("/api/admin/tenancies/{$tenancy->id}")
            ->assertStatus(422);

        // Checkout tenancy, then delete succeeds
        $this->actingAs($this->admin, 'sanctum')->postJson("/api/admin/tenancies/{$tenancy->id}/checkout", [
            'checkout_date' => '2026-11-07',
            'deposit_deduction' => 0,
        ])->assertStatus(200);

        $this->actingAs($this->admin, 'sanctum')->deleteJson("/api/admin/tenancies/{$tenancy->id}")
            ->assertStatus(200);
        $this->assertSoftDeleted('tenancies', ['id' => $tenancy->id]);
    }
}

