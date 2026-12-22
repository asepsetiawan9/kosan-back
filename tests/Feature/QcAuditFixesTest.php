<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Invoice;
use App\Models\Owner;
use App\Models\Payment;
use App\Models\PaymentPromise;
use App\Models\Property;
use App\Models\PublicComplaint;
use App\Models\Room;
use App\Models\RoomImage;
use App\Models\Tenancy;
use App\Models\TenantDocument;
use App\Models\User;
use App\Services\ReportService;
use App\Services\TenantExcelImportService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class QcAuditFixesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake('local');
        Storage::fake('public');

        $this->admin = User::factory()->create([
            'name' => 'Admin Audit',
            'email' => 'admin.audit@kosan.test',
            'phone' => '081200001111',
            'password' => Hash::make('SecretAdmin123!'),
            'role' => 'admin',
            'must_change_password' => false,
            'is_active' => true,
        ]);

        $this->tenant = User::factory()->create([
            'name' => 'Tenant Audit',
            'email' => 'tenant.audit@kosan.test',
            'phone' => '081300002222',
            'password' => Hash::make('SecretTenant123!'),
            'role' => 'penyewa',
            'must_change_password' => false,
            'is_active' => true,
        ]);
    }

    public function test_c1_midtrans_webhook_rejects_missing_invalid_or_unconfigured_signature(): void
    {
        $room = Room::create([
            'room_number' => 'W-01',
            'name' => 'Kamar W-01',
            'type' => 'standar',
            'base_price' => 1000000,
            'status' => 'terisi',
        ]);

        $tenancy = Tenancy::create([
            'room_id' => $room->id,
            'user_id' => $this->tenant->id,
            'tenant_name' => $this->tenant->name,
            'tenant_phone' => $this->tenant->phone,
            'start_date' => '2026-12-01',
            'billing_due_day' => 1,
            'status' => 'aktif',
        ]);

        $invoice = Invoice::create([
            'tenancy_id' => $tenancy->id,
            'invoice_number' => 'INV-W01',
            'period' => '2026-12',
            'total_amount' => 1000000,
            'paid_amount' => 0,
            'status' => 'belum_bayar',
            'due_date' => '2026-12-05',
        ]);

        Payment::create([
            'invoice_id' => $invoice->id,
            'amount' => 1000000,
            'method' => 'gateway',
            'gateway_provider' => 'midtrans',
            'gateway_transaction_id' => 'ORD-SEC-01',
            'status' => 'pending',
        ]);

        // Missing signature must be rejected 403
        $this->postJson('/api/webhook/payment/midtrans', [
            'order_id' => 'ORD-SEC-01',
            'status_code' => '200',
            'gross_amount' => '1000000.00',
            'transaction_status' => 'settlement',
        ])->assertStatus(403);

        // Invalid signature must be rejected 403
        $this->postJson('/api/webhook/payment/midtrans', [
            'order_id' => 'ORD-SEC-01',
            'status_code' => '200',
            'gross_amount' => '1000000.00',
            'transaction_status' => 'settlement',
            'signature_key' => 'tampered-signature',
        ])->assertStatus(403);

        // Unconfigured server key must fail closed 403
        $originalKey = config('services.midtrans.server_key');
        config(['services.midtrans.server_key' => '']);

        $this->postJson('/api/webhook/payment/midtrans', [
            'order_id' => 'ORD-SEC-01',
            'status_code' => '200',
            'gross_amount' => '1000000.00',
            'transaction_status' => 'settlement',
            'signature_key' => hash('sha512', 'ORD-SEC-012001000000.00'),
        ])->assertStatus(403);

        config(['services.midtrans.server_key' => $originalKey]);

        // Unsupported provider webhook must also fail closed 403
        $this->postJson('/api/webhook/payment/xendit', [
            'external_id' => 'ORD-SEC-01',
            'status' => 'PAID',
        ])->assertStatus(403);
    }

    public function test_c1_midtrans_webhook_recalculates_paid_amount_and_fulfills_promise(): void
    {
        $room = Room::create([
            'room_number' => 'W-02',
            'name' => 'Kamar W-02',
            'type' => 'deluxe',
            'base_price' => 1500000,
            'status' => 'terisi',
        ]);

        $tenancy = Tenancy::create([
            'room_id' => $room->id,
            'user_id' => $this->tenant->id,
            'tenant_name' => $this->tenant->name,
            'tenant_phone' => $this->tenant->phone,
            'start_date' => '2026-12-01',
            'billing_due_day' => 1,
            'status' => 'aktif',
        ]);

        $invoice = Invoice::create([
            'tenancy_id' => $tenancy->id,
            'invoice_number' => 'INV-W02',
            'period' => '2026-12',
            'total_amount' => 1500000,
            'paid_amount' => 999999, // intentionally stale to verify sum recalculation
            'status' => 'sebagian_dibayar',
            'due_date' => '2026-12-05',
        ]);

        Payment::create([
            'invoice_id' => $invoice->id,
            'amount' => 500000,
            'method' => 'manual_transfer',
            'status' => 'success',
            'verified_at' => now()->subDay(),
        ]);

        $promise = PaymentPromise::create([
            'invoice_id' => $invoice->id,
            'tenancy_id' => $tenancy->id,
            'promised_date' => now()->addDays(3)->toDateString(),
            'promised_amount' => 1000000,
            'status' => 'aktif',
            'created_by' => $this->admin->id,
        ]);

        $orderId = 'ORD-RECALC-02';
        Payment::create([
            'invoice_id' => $invoice->id,
            'amount' => 1000000,
            'method' => 'gateway',
            'gateway_provider' => 'midtrans',
            'gateway_transaction_id' => $orderId,
            'status' => 'pending',
        ]);

        $serverKey = (string) config('services.midtrans.server_key');
        $sig = hash('sha512', $orderId . '200' . '1000000.00' . $serverKey);

        $this->postJson('/api/webhook/payment/midtrans', [
            'order_id' => $orderId,
            'status_code' => '200',
            'gross_amount' => '1000000.00',
            'transaction_status' => 'settlement',
            'signature_key' => $sig,
        ])->assertOk()
            ->assertJsonPath('data.invoice_status', 'lunas');

        $invoice->refresh();
        $this->assertEquals(1500000.0, (float) $invoice->paid_amount);
        $this->assertEquals('lunas', $invoice->status);
        $this->assertEquals('ditepati', $promise->fresh()->status);
    }

    public function test_c3_manual_payment_proof_stored_on_private_local_disk_and_streamed(): void
    {
        $room = Room::create([
            'room_number' => 'P-03',
            'name' => 'Kamar P-03',
            'type' => 'standar',
            'base_price' => 1000000,
            'status' => 'terisi',
        ]);

        $tenancy = Tenancy::create([
            'room_id' => $room->id,
            'user_id' => $this->tenant->id,
            'tenant_name' => $this->tenant->name,
            'tenant_phone' => $this->tenant->phone,
            'start_date' => '2026-12-01',
            'billing_due_day' => 1,
            'status' => 'aktif',
        ]);

        $invoice = Invoice::create([
            'tenancy_id' => $tenancy->id,
            'invoice_number' => 'INV-P03',
            'period' => '2026-12',
            'total_amount' => 1000000,
            'paid_amount' => 0,
            'status' => 'belum_bayar',
            'due_date' => '2026-12-05',
        ]);

        $proof = UploadedFile::fake()->image('transfer-proof.png', 400, 400);

        $res = $this->actingAs($this->tenant, 'sanctum')
            ->postJson("/api/tenant/invoices/{$invoice->id}/manual-pay", [
                'amount' => 1000000,
                'proof_file' => $proof,
                'notes' => 'Transfer BCA',
            ]);

        $res->assertCreated();
        $paymentId = $res->json('data.id');
        $payment = Payment::findOrFail($paymentId);

        Storage::disk('local')->assertExists($payment->proof_file);
        Storage::disk('public')->assertMissing($payment->proof_file);

        $proofUrl = $res->json('data.proof_url');
        $this->assertNotEmpty($proofUrl);
        $streamRes = $this->get($proofUrl);
        $streamRes->assertOk();
    }

    public function test_c4_and_c6_tenant_cannot_login_at_admin_endpoint_and_unauthenticated_non_json_returns_401(): void
    {
        // Tenant rejected at /api/login
        $this->postJson('/api/login', [
            'email' => $this->tenant->email,
            'password' => 'SecretTenant123!',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['email']);

        // Admin still allowed at /api/login
        $this->postJson('/api/login', [
            'email' => $this->admin->email,
            'password' => 'SecretAdmin123!',
        ])->assertOk();

        // Tenant can still login via /api/tenant/login
        $this->postJson('/api/tenant/login', [
            'login' => $this->tenant->email,
            'password' => 'SecretTenant123!',
        ])->assertOk();

        // Unauthenticated non-JSON API request must return 401 JSON, never 500 Route [login] not defined
        $this->get('/api/admin/rooms')
            ->assertStatus(401)
            ->assertJson(['message' => 'Unauthenticated.']);
    }

    public function test_h1_and_m1_public_properties_all_room_counts_owner_phone_booking_resource_and_null_property_complaint(): void
    {
        for ($i = 1; $i <= 14; $i++) {
            Property::create([
                'name' => sprintf('Kosan Blok %02d', $i),
                'address' => "Jl. Blok {$i}",
                'city' => 'Bekasi',
                'owner_name' => "Pemilik {$i}",
                'owner_phone' => '0812999900' . str_pad((string) $i, 2, '0', STR_PAD_LEFT),
            ]);
        }

        $prop = Property::where('name', 'Kosan Blok 01')->firstOrFail();

        $kosongRoom = Room::create([
            'property_id' => $prop->id,
            'room_number' => 'K1',
            'name' => 'Kamar K1',
            'type' => 'standar',
            'base_price' => 1000000,
            'status' => 'kosong',
        ]);
        Room::create([
            'property_id' => $prop->id,
            'room_number' => 'K2',
            'name' => 'Kamar K2',
            'type' => 'deluxe',
            'base_price' => 1500000,
            'status' => 'terisi',
        ]);
        Room::create([
            'property_id' => $prop->id,
            'room_number' => 'K3',
            'name' => 'Kamar K3',
            'type' => 'vip',
            'base_price' => 2000000,
            'status' => 'maintenance',
        ]);

        // all=1 returns all 14 properties without clipping at 12
        $allRes = $this->getJson('/api/public/properties?all=1');
        $allRes->assertOk()
            ->assertJsonCount(14, 'data');

        $firstProp = collect($allRes->json('data'))->firstWhere('id', $prop->id);
        $this->assertEquals(3, $firstProp['total_rooms']);
        $this->assertEquals(1, $firstProp['available_rooms']);
        $this->assertEquals('Pemilik 1', $firstProp['owner_name']);
        $this->assertEquals('081299990001', $firstProp['owner_phone']);

        // Show also includes accurate total_rooms & owner_phone
        $this->getJson("/api/public/properties/{$prop->id}")
            ->assertOk()
            ->assertJsonPath('data.total_rooms', 3)
            ->assertJsonPath('data.available_rooms', 1)
            ->assertJsonPath('data.owner_phone', '081299990001');

        // BookingResource primary_image & ktp_mime
        RoomImage::create([
            'room_id' => $kosongRoom->id,
            'image_path' => 'rooms/sample.jpg',
            'is_primary' => true,
            'order' => 0,
        ]);
        $ktpPath = Storage::disk('local')->putFileAs(
            'private/ktp',
            UploadedFile::fake()->image('ktp-test.png', 200, 200),
            'ktp-test.png'
        );
        $booking = Booking::create([
            'room_id' => $kosongRoom->id,
            'name' => 'Calon Booking',
            'phone' => '081234561111',
            'ktp_file' => $ktpPath,
            'requested_move_in' => '2026-12-28',
            'status' => 'menunggu',
            'expires_at' => now()->addDays(3),
        ]);

        $bookingRes = $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/admin/bookings/{$booking->id}");
        $bookingRes->assertOk()
            ->assertJsonPath('data.ktp_mime', 'image/png');
        $this->assertStringContainsString('rooms/sample.jpg', (string) $bookingRes->json('data.room.primary_image'));

        // Public complaint with null property_id does not crash with 500
        $complaintRes = $this->postJson('/api/public/complaints', [
            'reporter_name' => 'Warga Sekitar',
            'reporter_phone' => '081234567890',
            'property_id' => null,
            'category' => 'kebersihan',
            'description' => 'Mohon perhatian kebersihan saluran air di area gerbang depan kosan.',
        ]);
        $complaintRes->assertCreated();

        $complaintId = $complaintRes->json('data.id');
        $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/admin/public-complaints/{$complaintId}")
            ->assertOk()
            ->assertJsonPath('data.property', null);
    }

    public function test_h2_room_tenancy_and_invoice_summaries_and_all_parameter(): void
    {
        $room1 = Room::create([
            'room_number' => 'S-1',
            'name' => 'Room S-1',
            'type' => 'standar',
            'base_price' => 1000000,
            'status' => 'dipesan',
        ]);
        $room2 = Room::create([
            'room_number' => 'S-2',
            'name' => 'Room S-2',
            'type' => 'deluxe',
            'base_price' => 1500000,
            'status' => 'terisi',
        ]);

        $tenancy = Tenancy::create([
            'room_id' => $room2->id,
            'user_id' => $this->tenant->id,
            'tenant_name' => $this->tenant->name,
            'tenant_phone' => $this->tenant->phone,
            'start_date' => '2026-12-01',
            'billing_due_day' => 5,
            'status' => 'aktif',
        ]);

        Invoice::create([
            'tenancy_id' => $tenancy->id,
            'invoice_number' => 'INV-SUM-1',
            'period' => '2026-12',
            'total_amount' => 1500000,
            'paid_amount' => 500000,
            'status' => 'sebagian_dibayar',
            'due_date' => '2026-12-05',
        ]);
        Invoice::create([
            'tenancy_id' => $tenancy->id,
            'invoice_number' => 'INV-SUM-2',
            'period' => '2026-11',
            'total_amount' => 1500000,
            'paid_amount' => 1500000,
            'status' => 'lunas',
            'due_date' => '2026-11-05',
        ]);

        // Room summary includes dipesan & by_type
        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/rooms')
            ->assertOk()
            ->assertJsonPath('summary.total', 2)
            ->assertJsonPath('summary.dipesan', 1)
            ->assertJsonPath('summary.terisi', 1)
            ->assertJsonPath('summary.by_type.standar', 1)
            ->assertJsonPath('summary.by_type.deluxe', 1);

        // Tenancy summary & all=1
        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/tenancies?all=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('summary.total', 1)
            ->assertJsonPath('summary.aktif', 1)
            ->assertJsonPath('summary.selesai', 0)
            ->assertJsonPath('summary.dibatalkan', 0);

        // Invoice summary & all=1
        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/invoices?all=1')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('summary.total', 2)
            ->assertJsonPath('summary.lunas', 1)
            ->assertJsonPath('summary.lunas_nominal', 1500000)
            ->assertJsonPath('summary.sebagian_dibayar', 1)
            ->assertJsonPath('summary.sebagian_dibayar_nominal', 1500000)
            ->assertJsonPath('summary.unpaid_count', 1)
            ->assertJsonPath('summary.unpaid_remaining_nominal', 1000000);
    }

    public function test_h3_room_blocks_manual_terisi_command_clamps_day_31_billing_scopes_invoice_and_negotiated_rent(): void
    {
        // 1. RoomService blocks manually setting terisi without active tenancy
        $kosongRoom = Room::create([
            'room_number' => 'H3-01',
            'name' => 'Kamar H3-01',
            'type' => 'vip',
            'base_price' => 2500000,
            'status' => 'kosong',
        ]);

        $this->actingAs($this->admin, 'sanctum')
            ->putJson("/api/admin/rooms/{$kosongRoom->id}", ['status' => 'terisi'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        // 2. Booking negotiation -> agreed_price persisted in monthly_rent, first invoice, monthly command, and contract
        $ktpPath = Storage::disk('local')->putFileAs(
            'private/ktp',
            UploadedFile::fake()->image('nego-ktp.png', 200, 200),
            'nego-ktp.png'
        );
        $booking = Booking::create([
            'room_id' => $kosongRoom->id,
            'name' => 'Nego Penghuni',
            'phone' => '081277776666',
            'email' => 'nego@example.com',
            'ktp_file' => $ktpPath,
            'requested_move_in' => '2026-01-15',
            'offered_price' => 2100000,
            'agreed_price' => 2150000,
            'status' => 'menunggu',
            'expires_at' => now()->addDays(3),
        ]);

        $this->actingAs($this->admin, 'sanctum')
            ->patchJson("/api/admin/bookings/{$booking->id}/approve")
            ->assertOk();

        $tenancy = Tenancy::where('room_id', $kosongRoom->id)->firstOrFail();
        $this->assertEquals(2150000.0, (float) $tenancy->monthly_rent);
        $this->assertEquals(2150000.0, $tenancy->effective_monthly_rent);

        // First monthly invoice created automatically using negotiated monthly_rent
        $this->assertDatabaseHas('invoices', [
            'tenancy_id' => $tenancy->id,
            'period' => '2026-01',
            'total_amount' => 2150000,
        ]);

        // Contract generation & ContractResource reflect negotiated monthly_rent
        $contractRes = $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/admin/tenancies/{$tenancy->id}/contract");
        $contractRes->assertCreated()
            ->assertJsonPath('data.tenancy.monthly_rent', 2150000)
            ->assertJsonPath('data.tenancy.room.price', 2150000);

        // Update billing_due_day to 31 -> syncs active unpaid invoice due_date and tests Feb 28 clamping
        $tenancy->update(['billing_due_day' => 31]);

        Carbon::setTestNow(Carbon::create(2026, 2, 28, 9, 0, 0));
        $this->artisan('invoices:generate-monthly')->assertExitCode(0);
        Carbon::setTestNow();

        $febInvoice = Invoice::where('tenancy_id', $tenancy->id)
            ->where('period', '2026-02')
            ->first();
        $this->assertNotNull($febInvoice);
        $this->assertEquals(2150000.0, (float) $febInvoice->total_amount);
        $this->assertEquals('2026-02-28', $febInvoice->due_date->format('Y-m-d'));

        // BillingController rejects mismatched invoice_id belonging to another tenancy
        $otherRoom = Room::create([
            'room_number' => 'H3-02',
            'name' => 'Kamar H3-02',
            'type' => 'standar',
            'base_price' => 1000000,
            'status' => 'terisi',
        ]);
        $otherTenancy = Tenancy::create([
            'room_id' => $otherRoom->id,
            'user_id' => $this->tenant->id,
            'tenant_name' => $this->tenant->name,
            'tenant_phone' => $this->tenant->phone,
            'start_date' => '2026-02-01',
            'billing_due_day' => 1,
            'status' => 'aktif',
        ]);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/admin/billing/generate-link', [
                'tenancy_id' => $otherTenancy->id,
                'invoice_id' => $febInvoice->id,
            ])
            ->assertStatus(422);
    }

    public function test_h3_resetting_invoice_to_belum_bayar_preserves_recorded_admin_payments(): void
    {
        $room = Room::create([
            'room_number' => 'R-01',
            'name' => 'Kamar R-01',
            'type' => 'standar',
            'base_price' => 1200000,
            'status' => 'terisi',
        ]);

        $tenancy = Tenancy::create([
            'room_id' => $room->id,
            'user_id' => $this->tenant->id,
            'tenant_name' => $this->tenant->name,
            'tenant_phone' => $this->tenant->phone,
            'start_date' => '2026-12-01',
            'billing_due_day' => 1,
            'status' => 'aktif',
        ]);

        $invoice = Invoice::create([
            'tenancy_id' => $tenancy->id,
            'invoice_number' => 'INV-PRESERVE-01',
            'period' => '2026-12',
            'total_amount' => 1200000,
            'paid_amount' => 0,
            'status' => 'belum_bayar',
            'due_date' => '2026-12-05',
        ]);

        // Record partial payment with custom notes via recordAdminPayment
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/admin/payments', [
                'invoice_id' => $invoice->id,
                'amount' => 400000,
                'source' => 'manual_admin',
                'notes' => 'Cicilan tunai resmi kwitansi #01',
            ])
            ->assertCreated();

        // Mark lunas -> creates quick-lunas payment for remaining 800k
        $this->actingAs($this->admin, 'sanctum')
            ->patchJson("/api/admin/invoices/{$invoice->id}/status", ['status' => 'lunas'])
            ->assertOk();

        // Reset to belum_bayar -> only removes quick-lunas payment, preserves recorded 400k!
        $resetRes = $this->actingAs($this->admin, 'sanctum')
            ->patchJson("/api/admin/invoices/{$invoice->id}/status", ['status' => 'belum_bayar']);

        $resetRes->assertOk()
            ->assertJsonPath('data.paid_amount', 400000)
            ->assertJsonPath('data.status', 'sebagian_dibayar');
    }

    public function test_h3_report_occupancy_excludes_maintenance_and_includes_trashed_tenancies(): void
    {
        $owner = Owner::create(['name' => 'Owner Report', 'phone' => '081111119999']);
        $prop = Property::create([
            'name' => 'Kosan Report',
            'address' => 'Jl. Report No. 1',
            'city' => 'Jakarta',
            'owner_name' => 'Owner Report',
        ]);

        $occupied = Room::create([
            'property_id' => $prop->id,
            'owner_id' => $owner->id,
            'room_number' => 'RP1',
            'name' => 'Kamar RP1',
            'type' => 'standar',
            'base_price' => 1000000,
            'status' => 'terisi',
        ]);
        Room::create([
            'property_id' => $prop->id,
            'owner_id' => $owner->id,
            'room_number' => 'RP2',
            'name' => 'Kamar RP2',
            'type' => 'standar',
            'base_price' => 1000000,
            'status' => 'kosong',
        ]);
        Room::create([
            'property_id' => $prop->id,
            'owner_id' => $owner->id,
            'room_number' => 'RP3',
            'name' => 'Kamar RP3',
            'type' => 'standar',
            'base_price' => 1000000,
            'status' => 'maintenance',
        ]);

        $tenancy = Tenancy::create([
            'room_id' => $occupied->id,
            'tenant_name' => 'Former Tenant',
            'tenant_phone' => '081255554444',
            'start_date' => '2026-10-01',
            'billing_due_day' => 1,
            'status' => 'selesai',
        ]);
        Invoice::create([
            'tenancy_id' => $tenancy->id,
            'invoice_number' => 'INV-TRASHED-1',
            'period' => '2026-10',
            'total_amount' => 1000000,
            'paid_amount' => 1000000,
            'status' => 'lunas',
            'due_date' => '2026-10-01',
        ]);
        $tenancy->delete();

        $reportService = app(ReportService::class);
        $propReport = $reportService->getPropertiesReport(10, 2026, $prop->id);

        // 1 occupied / (3 total - 1 maintenance) = 50.0%
        $this->assertEquals(50.0, $propReport['summary']['occupancy_rate']);
        $this->assertEquals(1000000.0, $propReport['summary']['total_collected']);
    }

    public function test_m1_admin_tenants_hides_file_paths_and_excel_import_fixes(): void
    {
        TenantDocument::create([
            'user_id' => $this->tenant->id,
            'document_type' => 'ktp',
            'file_path' => 'private/tenant-documents/secret-internal-path.jpg',
            'original_filename' => 'ktp.jpg',
            'mime_type' => 'image/jpeg',
            'file_size' => 1024,
            'is_verified' => false,
        ]);

        $res = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/tenants');

        $res->assertOk();
        $payload = json_encode($res->json());
        $this->assertIsString($payload);
        $this->assertStringNotContainsString('secret-internal-path.jpg', $payload);
        $this->assertArrayNotHasKey('file_path', $res->json('data.0.documents.0'));

        // Excel import fixes: type = standar, parseMoney decimals, custom period, random must_change_password
        $service = new TenantExcelImportService();
        $ref = new \ReflectionMethod($service, 'parseMoney');
        $ref->setAccessible(true);
        $this->assertEquals(500000.0, $ref->invoke($service, '500000.00'));
        $this->assertEquals(500000.0, $ref->invoke($service, '500000,00'));
        $this->assertEquals(1500000.0, $ref->invoke($service, 'Rp 1.500.000,00'));

        $execRes = $service->executeImport([[
            'row_index' => 1,
            'room_number' => 'EX01',
            'pemilik' => 'Owner Excel',
            'nama_kontak' => 'Penghuni Excel',
            'nomor_telepon' => '6281912341234',
            'status_kamar' => 'terisi',
            'is_empty_room' => false,
            'is_unpaid' => true,
            'base_price' => 500000.0,
            'tagihan_amount' => 500000.0,
            'tanggal_masuk' => '2026-12-01',
            'tempo' => 31,
            'lokasi' => 'Cikarang',
            'keterangan' => '',
        ]], ['period' => '2026-02']);

        $this->assertEquals(1, $execRes['rooms_created']);
        $this->assertEquals(1, $execRes['invoices_created']);

        $importedRoom = Room::where('room_number', 'EX01')->firstOrFail();
        $this->assertEquals('standar', $importedRoom->type);

        $importedUser = User::where('phone', '6281912341234')->firstOrFail();
        $this->assertTrue($importedUser->must_change_password);
        $this->assertFalse(Hash::check('password123', $importedUser->password));

        $importedInvoice = Invoice::where('period', '2026-02')->firstOrFail();
        $this->assertEquals('2026-02-28', $importedInvoice->due_date->format('Y-m-d'));
    }

    public function test_h3_and_m1_tenancy_auto_links_syncs_due_dates_billing_and_stream_sanitization(): void
    {
        // 1. TenancyService auto-creates penyewa user & updateTenancy syncs unpaid due dates on billing_due_day change
        $room = Room::create([
            'room_number' => 'TS-01',
            'name' => 'Kamar TS-01',
            'type' => 'deluxe',
            'base_price' => 1800000,
            'status' => 'kosong',
        ]);

        $createRes = $this->actingAs($this->admin, 'sanctum')->postJson('/api/admin/tenancies', [
            'room_id' => $room->id,
            'tenant_name' => 'Penghuni Baru Auto',
            'tenant_phone' => '081288889999',
            'tenant_email' => 'autobaru@example.com',
            'start_date' => '2026-04-01',
            'billing_due_day' => 5,
            'monthly_rent' => 1650000,
            'deposit_amount' => 0,
            'create_first_invoice' => true,
        ]);

        $createRes->assertCreated()
            ->assertJsonPath('data.monthly_rent', 1650000)
            ->assertJsonPath('data.effective_monthly_rent', 1650000);

        $tenancyId = $createRes->json('data.id');
        $autoUser = User::where('email', 'autobaru@example.com')->first();
        $this->assertNotNull($autoUser);
        $this->assertEquals('penyewa', $autoUser->role);
        $this->assertTrue($autoUser->must_change_password);
        $this->assertEquals($autoUser->id, $createRes->json('data.user_id'));

        $this->assertDatabaseHas('invoices', [
            'tenancy_id' => $tenancyId,
            'period' => '2026-04',
            'total_amount' => 1650000,
        ]);

        // Update billing_due_day to 31 -> April has 30 days so due_date becomes 2026-04-30
        $this->actingAs($this->admin, 'sanctum')->putJson("/api/admin/tenancies/{$tenancyId}", [
            'room_id' => $room->id,
            'tenant_name' => 'Penghuni Baru Auto',
            'tenant_phone' => '081288889999',
            'start_date' => '2026-04-01',
            'billing_due_day' => 31,
            'monthly_rent' => 1650000,
        ])->assertOk();

        $invoice = Invoice::where('tenancy_id', $tenancyId)->firstOrFail();
        $this->assertEquals('2026-04-30', $invoice->due_date->format('Y-m-d'));
        $this->assertEquals('2026-05-03', $invoice->due_date_2->format('Y-m-d'));
        $this->assertEquals('2026-05-07', $invoice->due_date_3->format('Y-m-d'));

        // 2. Billing & Report effective payment date uses verified_at ?? created_at
        Payment::create([
            'invoice_id' => $invoice->id,
            'amount' => 1650000,
            'method' => 'manual_transfer',
            'status' => 'success',
            'verified_at' => Carbon::create(2026, 4, 20, 10, 0, 0),
        ]);
        $invoice->update(['paid_amount' => 1650000, 'status' => 'lunas']);

        $targetsRes = $this->actingAs($this->admin, 'sanctum')->getJson('/api/admin/billing/targets');
        $targetsRes->assertOk();
        $target = collect($targetsRes->json('data'))->firstWhere('tenancy_id', $tenancyId);
        $this->assertEquals('2026-04-20', $target['last_payment_date']);

        $collected = app(ReportService::class)->getCollectedReport(4, 2026);
        $collectedItem = collect($collected['items'])->firstWhere('id', $invoice->id);
        $this->assertEquals('2026-04-20', $collectedItem['paid_at']);

        // 3. Content-Disposition sanitization for unsafe filename characters
        $fakePath = "private/tenant-documents/{$this->tenant->id}/safe.pdf";
        Storage::disk('local')->put($fakePath, '%PDF-1.4 dummy');
        $doc = TenantDocument::create([
            'user_id' => $this->tenant->id,
            'document_type' => 'kk',
            'file_path' => $fakePath,
            'original_filename' => "../../evil\"\r\nname.pdf",
            'mime_type' => 'application/pdf',
            'file_size' => 14,
            'is_verified' => false,
        ]);

        $docsRes = $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/admin/tenants/{$this->tenant->id}/documents")
            ->assertOk();
        $streamUrl = $docsRes->json('data.0.stream_url');
        $streamRes = $this->get($streamUrl);
        $streamRes->assertOk();
        $disposition = (string) $streamRes->headers->get('content-disposition');
        $this->assertStringNotContainsString("\r", $disposition);
        $this->assertStringNotContainsString("\n", $disposition);
        $this->assertStringNotContainsString('..', $disposition);

        // 4. Booking approve rejects admin phone/email collision
        $vacant = Room::create([
            'room_number' => 'BK-ADM',
            'name' => 'Kamar BK-ADM',
            'type' => 'standar',
            'base_price' => 1000000,
            'status' => 'kosong',
        ]);
        $collisionBooking = Booking::create([
            'room_id' => $vacant->id,
            'name' => 'Admin Collision',
            'phone' => $this->admin->phone,
            'email' => $this->admin->email,
            'ktp_file' => 'private/ktp/dummy.jpg',
            'requested_move_in' => '2026-12-01',
            'status' => 'menunggu',
            'expires_at' => now()->addDays(3),
        ]);

        $this->actingAs($this->admin, 'sanctum')
            ->patchJson("/api/admin/bookings/{$collisionBooking->id}/approve")
            ->assertStatus(422)
            ->assertJsonValidationErrors(['booking']);
    }
}
