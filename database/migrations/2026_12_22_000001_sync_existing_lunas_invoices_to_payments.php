<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Sinkronisasi tagihan yang sudah berstatus 'lunas' sebelum fitur riwayat pembayaran aktif
 * agar seluruh pelunasan lama muncul di tabel payments, serta mereset paid_amount yatim
 * pada tagihan non-lunas yang belum memiliki catatan transaksi di tabel payments.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            $lunasInvoices = DB::table('invoices')
                ->whereNull('deleted_at')
                ->where('status', 'lunas')
                ->where('total_amount', '>', 0)
                ->get();

            foreach ($lunasInvoices as $invoice) {
                $recordedSuccess = (float) DB::table('payments')
                    ->where('invoice_id', $invoice->id)
                    ->whereNull('deleted_at')
                    ->where('status', 'success')
                    ->sum('amount');

                $remaining = max(0.0, (float) $invoice->total_amount - $recordedSuccess);
                if ($remaining > 0.0) {
                    $timestamp = $invoice->updated_at ?? $invoice->created_at ?? now();

                    DB::table('payments')->insert([
                        'id' => (string) Str::orderedUuid(),
                        'invoice_id' => $invoice->id,
                        'amount' => $remaining,
                        'method' => 'manual_transfer',
                        'source' => 'manual_admin',
                        'status' => 'success',
                        'verified_at' => $timestamp,
                        'verified_by' => null,
                        'notes' => 'Sinkronisasi otomatis tagihan lunas.',
                        'created_at' => $timestamp,
                        'updated_at' => $timestamp,
                    ]);
                }

                if ((float) $invoice->paid_amount !== (float) $invoice->total_amount) {
                    DB::table('invoices')
                        ->where('id', $invoice->id)
                        ->update(['paid_amount' => $invoice->total_amount]);
                }
            }

            $nonLunasWithPaid = DB::table('invoices')
                ->whereNull('deleted_at')
                ->where('status', '!=', 'lunas')
                ->where('paid_amount', '>', 0)
                ->get();

            foreach ($nonLunasWithPaid as $invoice) {
                $recordedSuccess = (float) DB::table('payments')
                    ->where('invoice_id', $invoice->id)
                    ->whereNull('deleted_at')
                    ->where('status', 'success')
                    ->sum('amount');

                if ((float) $invoice->paid_amount !== $recordedSuccess) {
                    DB::table('invoices')
                        ->where('id', $invoice->id)
                        ->update(['paid_amount' => $recordedSuccess]);
                }
            }
        });
    }

    public function down(): void
    {
        // Sinkronisasi data historis bersifat idempotent dan tidak perlu di-rollback.
    }
};
