<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Invoice;
use App\Models\Owner;
use App\Models\Payment;
use App\Models\PaymentPromise;
use App\Models\Property;
use App\Models\Room;
use App\Models\Tenancy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DoorSearchAndPropertyReportTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::create([
            'name' => 'Admin Test',
            'email' => 'admin.door@test.com',
            'password' => Hash::make('password123'),
            'role' => 'admin',
            'is_active' => true,
        ]);
    }

    public function test_door_search_works_across_admin_and_public_endpoints_without_false_matches(): void
    {
        $owner = Owner::create([
            'name' => 'Ibu Rina',
            'phone' => '081199887766',
        ]);

        $propMelati = Property::create([
            'name' => 'Kosan Melati',
            'address' => 'Jl. Melati No. 1',
            'city' => 'Bandung',
            'owner_name' => 'Ibu Rina',
        ]);

        $propAnggrek = Property::create([
            'name' => 'Kosan Anggrek',
            'address' => 'Jl. Anggrek No. 2',
            'city' => 'Jakarta',
            'owner_name' => 'Ibu Rina',
        ]);

        $roomP01 = Room::create([
            'property_id' => $propMelati->id,
            'owner_id' => $owner->id,
            'room_number' => 'P01',
            'name' => 'Kamar P01',
            'type' => 'standar',
            'base_price' => 1500000,
            'status' => 'terisi',
        ]);

        $roomP10 = Room::create([
            'property_id' => $propMelati->id,
            'owner_id' => $owner->id,
            'room_number' => 'P10',
            'name' => 'Kamar P10',
            'type' => 'deluxe',
            'base_price' => 1800000,
            'status' => 'terisi',
        ]);

        $roomK02 = Room::create([
            'property_id' => $propAnggrek->id,
            'owner_id' => $owner->id,
            'room_number' => 'K-02',
            'name' => 'Unit K-02',
            'type' => 'vip',
            'base_price' => 2200000,
            'status' => 'kosong',
        ]);

        $tenancyP01 = Tenancy::create([
            'room_id' => $roomP01->id,
            'tenant_name' => 'Budi Santoso',
            'tenant_phone' => '081211110001',
            'start_date' => '2026-11-01',
            'billing_due_day' => 5,
            'deposit_amount' => 500000,
            'deposit_status' => 'ditahan',
            'status' => 'aktif',
        ]);

        $tenancyP10 = Tenancy::create([
            'room_id' => $roomP10->id,
            'tenant_name' => 'Siti Aminah',
            'tenant_phone' => '081222220010',
            'start_date' => '2026-11-01',
            'billing_due_day' => 10,
            'deposit_amount' => 500000,
            'deposit_status' => 'ditahan',
            'status' => 'aktif',
        ]);

        $invoiceP01 = Invoice::create([
            'tenancy_id' => $tenancyP01->id,
            'invoice_number' => 'INV-202611-0001-AAA',
            'period' => '2026-11',
            'total_amount' => 1500000,
            'paid_amount' => 0,
            'status' => 'belum_bayar',
            'due_date' => '2026-11-05',
        ]);

        $invoiceP10 = Invoice::create([
            'tenancy_id' => $tenancyP10->id,
            'invoice_number' => 'INV-202611-0002-BBB',
            'period' => '2026-11',
            'total_amount' => 1800000,
            'paid_amount' => 1800000,
            'status' => 'lunas',
            'due_date' => '2026-11-10',
        ]);

        Payment::create([
            'invoice_id' => $invoiceP01->id,
            'amount' => 1500000,
            'method' => 'manual_transfer',
            'source' => 'web',
            'status' => 'pending',
        ]);

        Payment::create([
            'invoice_id' => $invoiceP10->id,
            'amount' => 1800000,
            'method' => 'manual_transfer',
            'source' => 'web',
            'status' => 'success',
        ]);

        PaymentPromise::create([
            'invoice_id' => $invoiceP01->id,
            'tenancy_id' => $tenancyP01->id,
            'promised_date' => '2026-12-28',
            'promised_amount' => 1500000,
            'status' => 'aktif',
            'created_by' => $this->admin->id,
        ]);

        Booking::create([
            'room_id' => $roomK02->id,
            'name' => 'Calon Penghuni Dua',
            'phone' => '081355550002',
            'email' => 'calon2@example.com',
            'ktp_file' => 'private/ktp/dummy.jpg',
            'requested_move_in' => '2026-12-25',
            'status' => 'menunggu',
            'expires_at' => now()->addDays(3),
        ]);

        // 1. Rooms search ("pintu 01" finds P01 and NOT P10)
        $roomSearchRes = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/rooms?search=' . urlencode('pintu 01'));
        $roomSearchRes->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.room_number', 'P01');

        // 2. Tenancies search ("P01" and "pintu 1" and "P1")
        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/tenancies?search=P01')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.tenant_name', 'Budi Santoso');

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/tenancies?search=P1')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        // 3. Invoices search by pintu + property_id filter
        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/invoices?search=' . urlencode('pintu P01') . "&property_id={$propMelati->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.invoice_number', 'INV-202611-0001-AAA');

        // 4. Payments search by pintu
        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/payments?search=P01')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.invoice.invoice_number', 'INV-202611-0001-AAA');

        // 5. Payment promises search by pintu
        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/payment-promises?search=P01')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.tenancy.room.room_number', 'P01');

        // 6. Bookings search by flexible pintu ("K2" matches "K-02")
        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/bookings?search=K2')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.room.room_number', 'K-02');

        // 7. Billing targets search by pintu ("pintu 01")
        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/billing/targets?search=' . urlencode('pintu 01'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.room_number', 'P01');

        // 8. Admin properties search by door number
        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/properties?search=K-02')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Kosan Anggrek');

        // 9. Public rooms & public properties search by door ("k2" matches K-02, occupied P01 stays hidden)
        $this->getJson('/api/public/rooms?search=k2')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.room_number', 'K-02');

        $this->getJson('/api/public/rooms?search=P01')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->getJson('/api/public/properties?search=K2')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Kosan Anggrek');
    }

    public function test_property_kosan_report_calculates_occupancy_financials_filters_and_exports(): void
    {
        $owner = Owner::create(['name' => 'Pak Hendra', 'phone' => '081277778888']);

        $propA = Property::create([
            'name' => 'Kosan Asri A',
            'address' => 'Jl. Sudirman No. 10',
            'city' => 'Bandung',
            'owner_name' => 'Pak Hendra',
        ]);

        $propB = Property::create([
            'name' => 'Kosan Mawar B',
            'address' => 'Jl. Asia Afrika No. 20',
            'city' => 'Bandung',
            'owner_name' => 'Pak Hendra',
        ]);

        $roomA1 = Room::create([
            'property_id' => $propA->id,
            'owner_id' => $owner->id,
            'room_number' => 'P01',
            'name' => 'Kamar P01',
            'type' => 'standar',
            'base_price' => 1500000,
            'status' => 'terisi',
        ]);

        $roomA2 = Room::create([
            'property_id' => $propA->id,
            'owner_id' => $owner->id,
            'room_number' => 'P02',
            'name' => 'Kamar P02',
            'type' => 'standar',
            'base_price' => 1500000,
            'status' => 'kosong',
        ]);

        $roomB1 = Room::create([
            'property_id' => $propB->id,
            'owner_id' => $owner->id,
            'room_number' => 'B01',
            'name' => 'Kamar B01',
            'type' => 'deluxe',
            'base_price' => 2000000,
            'status' => 'terisi',
        ]);

        $tA1 = Tenancy::create([
            'room_id' => $roomA1->id,
            'tenant_name' => 'Andi Kosan A',
            'tenant_phone' => '081200001111',
            'start_date' => '2026-11-01',
            'billing_due_day' => 1,
            'deposit_amount' => 0,
            'deposit_status' => 'ditahan',
            'status' => 'aktif',
        ]);

        $tB1 = Tenancy::create([
            'room_id' => $roomB1->id,
            'tenant_name' => 'Rina Kosan B',
            'tenant_phone' => '081200002222',
            'start_date' => '2026-11-01',
            'billing_due_day' => 1,
            'deposit_amount' => 0,
            'deposit_status' => 'ditahan',
            'status' => 'aktif',
        ]);

        Invoice::create([
            'tenancy_id' => $tA1->id,
            'invoice_number' => 'INV-202611-0001-KA1',
            'period' => '2026-11',
            'total_amount' => 1500000,
            'paid_amount' => 1500000,
            'status' => 'lunas',
            'due_date' => '2026-11-01',
        ]);

        Invoice::create([
            'tenancy_id' => $tB1->id,
            'invoice_number' => 'INV-202611-0002-KB1',
            'period' => '2026-11',
            'total_amount' => 2000000,
            'paid_amount' => 500000,
            'status' => 'sebagian_dibayar',
            'due_date' => '2026-11-01',
        ]);

        // 1. Summary across both Kosan
        $resAll = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/reports/properties?month=11&year=2026');
        $resAll->assertOk()
            ->assertJsonPath('data.summary.properties_count', 2)
            ->assertJsonPath('data.summary.total_rooms', 3)
            ->assertJsonPath('data.summary.occupied_rooms', 2)
            ->assertJsonPath('data.summary.available_rooms', 1)
            ->assertJsonPath('data.summary.total_invoiced', 3500000)
            ->assertJsonPath('data.summary.total_collected', 2000000)
            ->assertJsonPath('data.summary.total_uncollected', 1500000)
            ->assertJsonPath('data.properties.0.property_name', 'Kosan Asri A')
            ->assertJsonPath('data.properties.0.total_rooms', 2)
            ->assertJsonPath('data.properties.0.occupied_rooms', 1)
            ->assertJsonPath('data.properties.0.occupancy_rate', 50);

        // 2. Search by door inside Kosan report
        $resSearch = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/reports/properties?month=11&year=2026&search=' . urlencode('pintu B1'));
        $resSearch->assertOk()
            ->assertJsonCount(1, 'data.properties')
            ->assertJsonPath('data.properties.0.property_name', 'Kosan Mawar B')
            ->assertJsonCount(1, 'data.properties.0.rooms')
            ->assertJsonPath('data.properties.0.rooms.0.room_number', 'B01');

        // 3. Full year (month=0) support
        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/reports/properties?month=0&year=2026')
            ->assertOk()
            ->assertJsonPath('data.summary.total_invoiced', 3500000);

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/reports/income?month=0&year=2026')
            ->assertOk()
            ->assertJsonPath('data.period.month', 0);

        // 4. Export Excel and PDF for Kosan Report
        $excelRes = $this->actingAs($this->admin, 'sanctum')
            ->get('/api/admin/reports/export?format=xlsx&type=properties&month=11&year=2026');
        $excelRes->assertOk();

        $pdfRes = $this->actingAs($this->admin, 'sanctum')
            ->get('/api/admin/reports/export?format=pdf&type=properties&month=11&year=2026');
        $pdfRes->assertOk();
        $this->assertStringStartsWith('%PDF-', (string) $pdfRes->getContent());
    }
}
