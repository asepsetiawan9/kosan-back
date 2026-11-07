<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Room;
use App\Models\Tenancy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Phase2BacklogInvoicePromiseTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Tenancy $tenancy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::create([
            'name' => 'Admin Test',
            'email' => 'admin@test.com',
            'password' => Hash::make('password123'),
            'role' => 'admin',
        ]);

        $room = Room::create([
            'room_number' => 'D-401',
            'name' => 'Kamar D-401',
            'type' => 'deluxe',
            'base_price' => 1750000,
            'status' => 'terisi',
        ]);

        $this->tenancy = Tenancy::create([
            'room_id' => $room->id,
            'tenant_name' => 'Budi Janji',
            'tenant_phone' => '081234567899',
            'start_date' => '2026-11-01',
            'billing_due_day' => 5,
            'deposit_amount' => 500000,
            'deposit_status' => 'ditahan',
            'status' => 'aktif',
        ]);
    }

    public function test_admin_can_create_and_edit_invoice_with_staged_due_dates(): void
    {
        $createRes = $this->actingAs($this->admin, 'sanctum')->postJson('/api/admin/invoices', [
            'tenancy_id' => $this->tenancy->id,
            'period' => '2026-11',
            'due_date' => '2026-11-05',
            'due_date_2' => '2026-11-08',
            'due_date_3' => '2026-11-12',
            'items' => [
                ['description' => 'Sewa Kamar Nov 2026', 'amount' => 1750000, 'item_type' => 'sewa'],
            ],
        ]);

        $createRes->assertStatus(201)
            ->assertJsonPath('data.due_date_1', '2026-11-05')
            ->assertJsonPath('data.due_date_2', '2026-11-08')
            ->assertJsonPath('data.due_date_3', '2026-11-12')
            ->assertJsonPath('data.total_amount', 1750000);

        $invoiceId = $createRes->json('data.id');

        // Edit Invoice
        $editRes = $this->actingAs($this->admin, 'sanctum')->putJson("/api/admin/invoices/{$invoiceId}", [
            'period' => '2026-11',
            'due_date' => '2026-11-06',
            'due_date_2' => '2026-11-10',
            'due_date_3' => '2026-11-15',
            'items' => [
                ['description' => 'Sewa Kamar Nov 2026', 'amount' => 1750000, 'item_type' => 'sewa'],
                ['description' => 'Iuran Listrik', 'amount' => 150000, 'item_type' => 'listrik'],
            ],
        ]);

        $editRes->assertStatus(200)
            ->assertJsonPath('data.due_date_1', '2026-11-06')
            ->assertJsonPath('data.due_date_2', '2026-11-10')
            ->assertJsonPath('data.due_date_3', '2026-11-15')
            ->assertJsonPath('data.total_amount', 1900000);
    }

    public function test_admin_can_manage_payment_promises_and_marking_invoice_paid_fulfills_promise(): void
    {
        $createRes = $this->actingAs($this->admin, 'sanctum')->postJson('/api/admin/invoices', [
            'tenancy_id' => $this->tenancy->id,
            'period' => '2026-11',
            'due_date' => '2026-11-05',
            'items' => [
                ['description' => 'Sewa Kamar Nov 2026', 'amount' => 1750000, 'item_type' => 'sewa'],
            ],
        ]);
        $invoiceId = $createRes->json('data.id');

        // Create payment promise
        $promiseRes = $this->actingAs($this->admin, 'sanctum')->postJson("/api/admin/invoices/{$invoiceId}/payment-promises", [
            'promised_date' => now()->addDays(5)->toDateString(),
            'promised_amount' => 1750000,
            'notes' => 'Janji bayar gajian tanggal 12',
        ]);

        $promiseRes->assertStatus(201)
            ->assertJsonPath('data.status', 'aktif')
            ->assertJsonPath('data.promised_amount', 1750000);

        $promiseId = $promiseRes->json('data.id');

        // List payment promises
        $listRes = $this->actingAs($this->admin, 'sanctum')->getJson('/api/admin/payment-promises?status=aktif');
        $listRes->assertStatus(200)
            ->assertJsonCount(1, 'data');

        // Marking invoice as lunas automatically marks active promise as ditepati
        $this->actingAs($this->admin, 'sanctum')->patchJson("/api/admin/invoices/{$invoiceId}/status", [
            'status' => 'lunas',
        ])->assertStatus(200);

        $this->assertDatabaseHas('payment_promises', [
            'id' => $promiseId,
            'status' => 'ditepati',
        ]);

        // Paid invoice cannot be edited
        $this->actingAs($this->admin, 'sanctum')->putJson("/api/admin/invoices/{$invoiceId}", [
            'due_date' => '2026-11-10',
            'items' => [
                ['description' => 'Sewa', 'amount' => 1000000, 'item_type' => 'sewa'],
            ],
        ])->assertStatus(422);
    }
}

