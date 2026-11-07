<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Owner;
use App\Models\Room;
use App\Models\Tenancy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Phase3BacklogReportsTest extends TestCase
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

    public function test_owners_uncollected_and_collected_reports_return_accurate_metrics(): void
    {
        $owner = Owner::create([
            'name' => 'Bapak Pemilik 1',
            'phone' => '081122334455',
            'bank_name' => 'Mandiri',
            'bank_account_number' => '9988776655',
            'bank_account_holder' => 'Bapak Pemilik 1',
        ]);

        $room1 = Room::create([
            'owner_id' => $owner->id,
            'room_number' => 'K-01',
            'name' => 'Kamar K-01',
            'type' => 'standar',
            'base_price' => 1500000,
            'status' => 'terisi',
        ]);

        $room2 = Room::create([
            'owner_id' => $owner->id,
            'room_number' => 'K-02',
            'name' => 'Kamar K-02',
            'type' => 'deluxe',
            'base_price' => 2000000,
            'status' => 'terisi',
        ]);

        $tenancy1 = Tenancy::create([
            'room_id' => $room1->id,
            'tenant_name' => 'Penghuni Lunas',
            'tenant_phone' => '081211112222',
            'start_date' => '2026-11-01',
            'billing_due_day' => 1,
            'deposit_amount' => 0,
            'deposit_status' => 'ditahan',
            'status' => 'aktif',
        ]);

        $tenancy2 = Tenancy::create([
            'room_id' => $room2->id,
            'tenant_name' => 'Penghuni Nunggak',
            'tenant_phone' => '081233334444',
            'start_date' => '2026-11-01',
            'billing_due_day' => 1,
            'deposit_amount' => 0,
            'deposit_status' => 'ditahan',
            'status' => 'aktif',
        ]);

        Invoice::create([
            'tenancy_id' => $tenancy1->id,
            'invoice_number' => 'INV-202611-0001-LNS',
            'period' => '2026-11',
            'total_amount' => 1500000,
            'paid_amount' => 1500000,
            'status' => 'lunas',
            'due_date' => '2026-11-01',
        ]);

        Invoice::create([
            'tenancy_id' => $tenancy2->id,
            'invoice_number' => 'INV-202611-0002-NGK',
            'period' => '2026-11',
            'total_amount' => 2000000,
            'paid_amount' => 0,
            'status' => 'belum_bayar',
            'due_date' => '2026-11-01',
        ]);

        // 1. Laporan per Pemilik
        $ownersRes = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/reports/owners?month=11&year=2026');
        $ownersRes->assertStatus(200)
            ->assertJsonPath('data.summary.total_invoiced', 3500000)
            ->assertJsonPath('data.summary.total_collected', 1500000)
            ->assertJsonPath('data.summary.total_uncollected', 2000000)
            ->assertJsonPath('data.owners.0.owner_name', 'Bapak Pemilik 1')
            ->assertJsonPath('data.owners.0.total_rooms', 2);

        // 2. Laporan Belum Tertagih
        $uncollectedRes = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/reports/uncollected?month=11&year=2026');
        $uncollectedRes->assertStatus(200)
            ->assertJsonPath('data.summary.invoices_count', 1)
            ->assertJsonPath('data.summary.total_outstanding', 2000000)
            ->assertJsonPath('data.items.0.tenant_name', 'Penghuni Nunggak');

        // 3. Laporan Tertagih
        $collectedRes = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/reports/collected?month=11&year=2026');
        $collectedRes->assertStatus(200)
            ->assertJsonPath('data.summary.invoices_count', 1)
            ->assertJsonPath('data.summary.total_collected', 1500000)
            ->assertJsonPath('data.items.0.tenant_name', 'Penghuni Lunas');
    }
}

