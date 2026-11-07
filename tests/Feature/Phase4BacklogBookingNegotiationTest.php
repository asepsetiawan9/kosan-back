<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Phase4BacklogBookingNegotiationTest extends TestCase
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

    public function test_admin_can_negotiate_booking_price_and_approve_with_agreed_price(): void
    {
        $room = Room::create([
            'room_number' => 'N-101',
            'name' => 'Kamar N-101',
            'type' => 'vip',
            'base_price' => 2500000,
            'status' => 'kosong',
        ]);

        $booking = Booking::create([
            'room_id' => $room->id,
            'name' => 'Tamu Nego',
            'phone' => '081277778888',
            'ktp_file' => 'private/ktp/dummy.jpg',
            'requested_move_in' => '2026-11-15',
            'status' => 'menunggu',
            'expires_at' => now()->addDays(3),
        ]);

        // 1. Calon penghuni menawar Rp 2.100.000
        $neg1 = $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/admin/bookings/{$booking->id}/negotiate", [
                'party' => 'calon_penghuni',
                'offered_price' => 2100000,
                'notes' => 'Menawar sewa 6 bulan sekaligus',
                'accept_deal' => false,
            ]);

        $neg1->assertStatus(200)
            ->assertJsonPath('data.offered_price', 2100000)
            ->assertJsonPath('data.agreed_price', null)
            ->assertJsonCount(1, 'data.negotiations');

        // 2. Admin menyepakati di angka Rp 2.250.000
        $neg2 = $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/admin/bookings/{$booking->id}/negotiate", [
                'party' => 'admin',
                'offered_price' => 2250000,
                'notes' => 'Disepakati Rp 2.250.000/bln',
                'accept_deal' => true,
            ]);

        $neg2->assertStatus(200)
            ->assertJsonPath('data.offered_price', 2250000)
            ->assertJsonPath('data.agreed_price', 2250000)
            ->assertJsonCount(2, 'data.negotiations');

        // 3. Approve booking -> tenancy uses agreed_price
        $approveRes = $this->actingAs($this->admin, 'sanctum')
            ->patchJson("/api/admin/bookings/{$booking->id}/approve");

        $approveRes->assertStatus(200);
        $this->assertDatabaseHas('tenancies', [
            'room_id' => $room->id,
            'tenant_name' => 'Tamu Nego',
            'deposit_amount' => 2250000,
        ]);
    }
}

