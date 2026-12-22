<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentPromise;
use App\Models\Property;
use App\Models\Room;
use App\Models\Tenancy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PaymentHistoryTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $tenantA;
    private User $tenantB;
    private Invoice $invoiceA;
    private Invoice $invoiceB;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->admin = User::create([
            'name' => 'Admin Keuangan',
            'email' => 'admin.pay@test.com',
            'password' => Hash::make('password123'),
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->tenantA = User::create([
            'name' => 'Penghuni A',
            'email' => 'penghuni.a@test.com',
            'phone' => '081211111111',
            'password' => Hash::make('password123'),
            'role' => 'penyewa',
            'must_change_password' => false,
            'is_active' => true,
        ]);

        $this->tenantB = User::create([
            'name' => 'Penghuni B',
            'email' => 'penghuni.b@test.com',
            'phone' => '081222222222',
            'password' => Hash::make('password123'),
            'role' => 'penyewa',
            'must_change_password' => false,
            'is_active' => true,
        ]);

        $propA = Property::create([
            'name' => 'Kosan Dahlia',
            'address' => 'Jl. Dahlia No. 5',
            'city' => 'Bandung',
            'owner_name' => 'Ibu Sari',
        ]);

        $propB = Property::create([
            'name' => 'Kosan Kenanga',
            'address' => 'Jl. Kenanga No. 8',
            'city' => 'Jakarta',
            'owner_name' => 'Ibu Sari',
        ]);

        $roomA = Room::create([
            'property_id' => $propA->id,
            'room_number' => 'P01',
            'name' => 'Kamar P01',
            'type' => 'standar',
            'base_price' => 1500000,
            'status' => 'terisi',
        ]);

        $roomB = Room::create([
            'property_id' => $propB->id,
            'room_number' => 'P02',
            'name' => 'Kamar P02',
            'type' => 'deluxe',
            'base_price' => 2000000,
            'status' => 'terisi',
        ]);

        $tenancyA = Tenancy::create([
            'room_id' => $roomA->id,
            'user_id' => $this->tenantA->id,
            'tenant_name' => 'Penghuni A',
            'tenant_phone' => '081211111111',
            'start_date' => '2026-12-01',
            'billing_due_day' => 1,
            'deposit_amount' => 0,
            'deposit_status' => 'ditahan',
            'status' => 'aktif',
        ]);

        $tenancyB = Tenancy::create([
            'room_id' => $roomB->id,
            'user_id' => $this->tenantB->id,
            'tenant_name' => 'Penghuni B',
            'tenant_phone' => '081222222222',
            'start_date' => '2026-12-01',
            'billing_due_day' => 1,
            'deposit_amount' => 0,
            'deposit_status' => 'ditahan',
            'status' => 'aktif',
        ]);

        $this->invoiceA = Invoice::create([
            'tenancy_id' => $tenancyA->id,
            'invoice_number' => 'INV-202612-0001-PA',
            'period' => '2026-12',
            'total_amount' => 1500000,
            'paid_amount' => 0,
            'status' => 'belum_bayar',
            'due_date' => '2026-12-05',
        ]);

        $this->invoiceB = Invoice::create([
            'tenancy_id' => $tenancyB->id,
            'invoice_number' => 'INV-202612-0002-PB',
            'period' => '2026-12',
            'total_amount' => 2000000,
            'paid_amount' => 0,
            'status' => 'belum_bayar',
            'due_date' => '2026-12-05',
        ]);
    }

    public function test_marking_invoice_lunas_and_resetting_syncs_payment_history(): void
    {
        // Quick mark lunas creates a manual_admin success payment
        $this->actingAs($this->admin, 'sanctum')
            ->patchJson("/api/admin/invoices/{$this->invoiceA->id}/status", ['status' => 'lunas'])
            ->assertOk();

        $this->assertDatabaseHas('payments', [
            'invoice_id' => $this->invoiceA->id,
            'amount' => 1500000,
            'method' => 'manual_transfer',
            'source' => 'manual_admin',
            'status' => 'success',
            'verified_by' => $this->admin->id,
        ]);

        // Reset back to belum_bayar soft-deletes auto manual_admin payment & zeroes paid_amount
        $this->actingAs($this->admin, 'sanctum')
            ->patchJson("/api/admin/invoices/{$this->invoiceA->id}/status", ['status' => 'belum_bayar'])
            ->assertOk()
            ->assertJsonPath('data.paid_amount', 0)
            ->assertJsonPath('data.status', 'belum_bayar');

        $this->assertSoftDeleted('payments', ['invoice_id' => $this->invoiceA->id]);
    }

    public function test_admin_can_record_partial_and_full_payments_with_validation_and_export(): void
    {
        $promise = PaymentPromise::create([
            'invoice_id' => $this->invoiceA->id,
            'tenancy_id' => $this->invoiceA->tenancy_id,
            'promised_date' => '2026-12-30',
            'promised_amount' => 1500000,
            'status' => 'aktif',
            'created_by' => $this->admin->id,
        ]);

        // Overpayment must fail validation/422
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/admin/payments', [
                'invoice_id' => $this->invoiceA->id,
                'amount' => 2000000,
            ])
            ->assertStatus(422);

        // Partial payment (500,000 via whatsapp) -> invoice becomes sebagian_dibayar
        $partialRes = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/admin/payments', [
                'invoice_id' => $this->invoiceA->id,
                'amount' => 500000,
                'source' => 'whatsapp',
                'paid_at' => '2026-12-10',
                'notes' => 'DP sewa via WA BCA',
                'proof_file' => UploadedFile::fake()->image('dp.jpg', 400, 400),
            ]);

        $partialRes->assertCreated()
            ->assertJsonPath('data.status', 'success')
            ->assertJsonPath('data.source', 'whatsapp')
            ->assertJsonPath('data.amount', 500000);

        $this->assertEquals('sebagian_dibayar', $this->invoiceA->fresh()->status);
        $this->assertEquals(500000.0, (float) $this->invoiceA->fresh()->paid_amount);

        // Remaining payment (1,000,000 via manual_admin) -> invoice becomes lunas & promise becomes ditepati
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/admin/payments', [
                'invoice_id' => $this->invoiceA->id,
                'amount' => 1000000,
                'source' => 'manual_admin',
                'paid_at' => '2026-12-22',
                'notes' => 'Pelunasan tunai di kantor',
            ])
            ->assertCreated();

        $this->assertEquals('lunas', $this->invoiceA->fresh()->status);
        $this->assertEquals('ditepati', $promise->fresh()->status);

        // History index with summary & door search
        $historyRes = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/payments?search=' . urlencode('pintu 01'));
        $historyRes->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('summary.success_count', 2)
            ->assertJsonPath('summary.success_amount', 1500000);

        // Export Excel and PDF
        $this->actingAs($this->admin, 'sanctum')
            ->get('/api/admin/payments/export?format=xlsx&search=P01')
            ->assertOk();

        $pdfRes = $this->actingAs($this->admin, 'sanctum')
            ->get('/api/admin/payments/export?format=pdf&search=P01');
        $pdfRes->assertOk();
        $this->assertStringStartsWith('%PDF-', (string) $pdfRes->getContent());
    }

    public function test_tenant_can_view_only_own_payment_history(): void
    {
        Payment::create([
            'invoice_id' => $this->invoiceA->id,
            'amount' => 1500000,
            'method' => 'manual_transfer',
            'source' => 'manual_admin',
            'status' => 'success',
            'verified_at' => now(),
            'verified_by' => $this->admin->id,
            'notes' => 'Bayar Penghuni A',
        ]);

        Payment::create([
            'invoice_id' => $this->invoiceB->id,
            'amount' => 2000000,
            'method' => 'manual_transfer',
            'source' => 'whatsapp',
            'status' => 'pending',
            'notes' => 'Bayar Penghuni B',
        ]);

        $resA = $this->actingAs($this->tenantA, 'sanctum')
            ->getJson('/api/tenant/payments');

        $resA->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.notes', 'Bayar Penghuni A')
            ->assertJsonPath('summary.success_count', 1)
            ->assertJsonPath('summary.success_amount', 1500000)
            ->assertJsonPath('summary.pending_count', 0);

        $resB = $this->actingAs($this->tenantB, 'sanctum')
            ->getJson('/api/tenant/payments');

        $resB->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.notes', 'Bayar Penghuni B')
            ->assertJsonPath('summary.pending_count', 1)
            ->assertJsonPath('summary.pending_amount', 2000000);
    }

    public function test_admin_can_view_tenancy_detail_with_isolated_payment_history(): void
    {
        Payment::create([
            'invoice_id' => $this->invoiceA->id,
            'amount' => 1500000,
            'method' => 'manual_transfer',
            'source' => 'manual_admin',
            'status' => 'success',
            'verified_at' => now(),
            'verified_by' => $this->admin->id,
            'notes' => 'Pelunasan Penyewa A',
        ]);

        Payment::create([
            'invoice_id' => $this->invoiceB->id,
            'amount' => 2000000,
            'method' => 'manual_transfer',
            'source' => 'whatsapp',
            'status' => 'pending',
            'notes' => 'Pembayaran Penyewa B',
        ]);

        $tenancyIdA = $this->invoiceA->tenancy_id;

        $detailRes = $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/admin/tenancies/{$tenancyIdA}");

        $detailRes->assertOk()
            ->assertJsonPath('data.id', $tenancyIdA)
            ->assertJsonPath('data.room.property.name', 'Kosan Dahlia')
            ->assertJsonPath('data.invoices.0.payments.0.notes', 'Pelunasan Penyewa A');

        $paymentsRes = $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/admin/payments?tenancy_id={$tenancyIdA}");

        $paymentsRes->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.notes', 'Pelunasan Penyewa A')
            ->assertJsonPath('summary.total_count', 1)
            ->assertJsonPath('summary.success_count', 1)
            ->assertJsonPath('summary.success_amount', 1500000)
            ->assertJsonPath('summary.pending_count', 0);
    }

    public function test_marking_invoice_with_stale_paid_amount_and_pending_proof_creates_payment_history(): void
    {
        // Simulate legacy dirty invoice: status belum_bayar but paid_amount == total_amount and 0 payments
        $this->invoiceA->update([
            'status' => 'belum_bayar',
            'paid_amount' => 1500000,
        ]);

        $pendingProof = Payment::create([
            'invoice_id' => $this->invoiceA->id,
            'amount' => 1500000,
            'method' => 'manual_transfer',
            'source' => 'web',
            'status' => 'pending',
            'notes' => 'Upload bukti lama',
        ]);

        $this->actingAs($this->admin, 'sanctum')
            ->patchJson("/api/admin/invoices/{$this->invoiceA->id}/status", ['status' => 'lunas'])
            ->assertOk()
            ->assertJsonPath('data.status', 'lunas')
            ->assertJsonPath('data.paid_amount', 1500000);

        $this->assertDatabaseHas('payments', [
            'invoice_id' => $this->invoiceA->id,
            'amount' => 1500000,
            'source' => 'manual_admin',
            'status' => 'success',
        ]);

        $this->assertEquals('failed', $pendingProof->fresh()->status);

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/payments?status=success')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('summary.success_count', 1)
            ->assertJsonPath('summary.success_amount', 1500000)
            ->assertJsonPath('summary.pending_count', 0);

        $this->actingAs($this->tenantA, 'sanctum')
            ->getJson('/api/tenant/payments?status=success')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('summary.success_amount', 1500000);
    }
}
