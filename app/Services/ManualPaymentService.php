<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\SendWhatsAppNotificationJob;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use App\Repositories\Contracts\PaymentRepositoryInterface;
use App\Support\AdminContact;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use InvalidArgumentException;

class ManualPaymentService
{
    public function __construct(
        protected PaymentRepositoryInterface $paymentRepository
    ) {}

    /**
     * Submit a manual bank transfer payment proof by tenant.
     */
    public function submitManualPayment(
        Invoice $invoice,
        float $amount,
        UploadedFile $proofFile,
        ?string $notes = null
    ): Payment {
        $remaining = (float) $invoice->total_amount - (float) $invoice->paid_amount;
        if ($remaining <= 0 || $invoice->status === 'lunas') {
            throw new InvalidArgumentException('Tagihan ini sudah lunas sepenuhnya.');
        }

        if ($amount <= 0) {
            throw new InvalidArgumentException('Nominal pembayaran harus lebih besar dari 0.');
        }

        // Generate safe randomized filename for sensitive financial proof on private local disk
        $extension = $proofFile->getClientOriginalExtension() ?: 'jpg';
        $filename = 'proof_' . (string) Str::uuid() . '.' . $extension;
        $path = $proofFile->storeAs('private/payment_proofs', $filename, 'local');

        return DB::transaction(function () use ($invoice, $amount, $path, $notes) {
            $payment = $this->paymentRepository->create([
                'invoice_id' => $invoice->id,
                'amount' => $amount,
                'method' => 'manual_transfer',
                'proof_file' => $path,
                'status' => 'pending',
                'notes' => $notes,
            ]);

            // Mark invoice status as waiting verification
            $invoice->update([
                'status' => 'menunggu_verifikasi',
            ]);

            // Dispatch notification to admin WhatsApp if configured
            $adminPhone = AdminContact::whatsappNumber();
            if ($adminPhone !== '') {
                $tenantName = $invoice->tenancy?->tenant_name ?? 'Penghuni';
                $msg = "Halo Admin, penghuni {$tenantName} telah mengunggah bukti transfer manual untuk tagihan {$invoice->invoice_number} sebesar Rp " .
                    number_format($amount, 0, ',', '.') .
                    ". Silakan periksa dan verifikasi melalui dashboard admin.";
                SendWhatsAppNotificationJob::dispatch($adminPhone, $msg, 'manual_payment_submitted');
            }

            return $payment;
        });
    }

    /**
     * Verify (approve or reject) a manual payment by admin.
     */
    public function verifyPayment(
        Payment $payment,
        string $action,
        ?string $notes,
        User $admin
    ): Payment {
        if ($payment->status !== 'pending') {
            throw new InvalidArgumentException('Pembayaran ini sudah pernah diproses sebelumnya.');
        }

        if (!in_array($action, ['approve', 'reject'], true)) {
            throw new InvalidArgumentException("Aksi tidak valid. Hanya 'approve' atau 'reject'.");
        }

        return DB::transaction(function () use ($payment, $action, $notes, $admin) {
            $invoice = Invoice::query()->lockForUpdate()->find($payment->invoice_id);
            if (!$invoice) {
                throw new InvalidArgumentException('Invoice terkait tidak ditemukan.');
            }

            $tenantPhone = $invoice->tenancy?->tenant_phone;
            $tenantName = $invoice->tenancy?->tenant_name ?? 'Penghuni';

            if ($action === 'approve') {
                $recordedSuccess = (float) Payment::where('invoice_id', $invoice->id)
                    ->where('status', 'success')
                    ->sum('amount');
                if ($invoice->status === 'lunas' || $recordedSuccess >= (float) $invoice->total_amount) {
                    throw new InvalidArgumentException('Tagihan terkait sudah lunas sepenuhnya. Tolak bukti duplikat ini atau reset tagihan terlebih dahulu.');
                }

                $payment->update([
                    'status' => 'success',
                    'verified_at' => now(),
                    'verified_by' => $admin->id,
                    'notes' => $notes ?: 'Disetujui oleh admin.',
                ]);

                $newPaidAmount = $recordedSuccess + (float) $payment->amount;
                $invoice->paid_amount = $newPaidAmount;

                if ($newPaidAmount >= (float) $invoice->total_amount) {
                    $invoice->status = 'lunas';
                    $invoice->paymentPromises()->where('status', 'aktif')->update(['status' => 'ditepati']);
                } else {
                    $invoice->status = 'sebagian_dibayar';
                }

                $invoice->save();

                if ($tenantPhone) {
                    $msg = "Halo {$tenantName}, pembayaran transfer Anda untuk tagihan {$invoice->invoice_number} sebesar Rp " .
                        number_format((float) $payment->amount, 0, ',', '.') .
                        " telah DISETUJUI oleh pengelola. Status tagihan: " . strtoupper($invoice->status) . ". Terima kasih!";
                    SendWhatsAppNotificationJob::dispatch($tenantPhone, $msg, 'payment_verified');
                }
            } else {
                // Reject payment
                $payment->update([
                    'status' => 'failed',
                    'verified_at' => now(),
                    'verified_by' => $admin->id,
                    'notes' => $notes ?: 'Ditolak oleh admin.',
                ]);

                // Restore invoice status based on previous paid amount
                if ((float) $invoice->paid_amount > 0) {
                    $invoice->status = 'sebagian_dibayar';
                } else {
                    $invoice->status = 'belum_bayar';
                }
                $invoice->save();

                if ($tenantPhone) {
                    $reason = $notes ? " Alasan: {$notes}" : '';
                    $msg = "Halo {$tenantName}, konfirmasi pembayaran transfer untuk tagihan {$invoice->invoice_number} DITOLAK oleh pengelola.{$reason} Silakan unggah bukti transfer yang valid.";
                    SendWhatsAppNotificationJob::dispatch($tenantPhone, $msg, 'payment_rejected');
                }
            }

            return $payment->fresh(['invoice', 'verifier']);
        });
    }

    /**
     * Record a manual/cash/WA payment directly by admin into payment history.
     *
     * @param array<string, mixed> $data
     */
    public function recordAdminPayment(array $data, User $admin, ?UploadedFile $proofFile = null): Payment
    {
        $amount = (float) ($data['amount'] ?? 0);
        if ($amount <= 0) {
            throw new InvalidArgumentException('Nominal pembayaran harus lebih besar dari 0.');
        }

        return DB::transaction(function () use ($data, $admin, $proofFile, $amount) {
            $invoice = Invoice::query()->lockForUpdate()->find($data['invoice_id']);
            if (!$invoice) {
                throw new InvalidArgumentException('Tagihan tidak ditemukan.');
            }

            if ($invoice->status === 'lunas' || $invoice->status === 'dibatalkan') {
                throw new InvalidArgumentException('Tagihan sudah berstatus ' . strtoupper($invoice->status) . ' dan tidak dapat menerima pembayaran baru.');
            }

            $recordedSuccess = (float) Payment::where('invoice_id', $invoice->id)
                ->where('status', 'success')
                ->sum('amount');
            $remaining = max(0.0, (float) $invoice->total_amount - $recordedSuccess);
            if ($remaining <= 0) {
                throw new InvalidArgumentException('Sisa tagihan sudah Rp 0.');
            }

            if ($amount > $remaining) {
                throw new InvalidArgumentException(
                    'Nominal pembayaran melebihi sisa tagihan sebesar Rp ' . number_format($remaining, 0, ',', '.') . '.'
                );
            }

            $proofPath = null;
            $proofMime = null;
            $proofSize = null;
            $proofSha256 = null;
            $isDuplicate = false;

            if ($proofFile) {
                $proofSha256 = hash_file('sha256', $proofFile->getRealPath()) ?: null;
                $isDuplicate = $proofSha256 !== null && $this->paymentRepository->findByProofSha256($proofSha256) !== null;
                $proofMime = $proofFile->getClientMimeType();
                $proofSize = $proofFile->getSize();
                $extension = $proofFile->getClientOriginalExtension() ?: 'jpg';
                $filename = 'proof_' . (string) Str::uuid() . '.' . $extension;
                $proofPath = $proofFile->storeAs('private/payment_proofs', $filename, 'local');
            }

            $verifiedAt = !empty($data['paid_at'])
                ? Carbon::parse((string) $data['paid_at'])->setTimeFrom(now())
                : now();

            $payment = $this->paymentRepository->create([
                'invoice_id' => $invoice->id,
                'amount' => $amount,
                'method' => $data['method'] ?? 'manual_transfer',
                'source' => $data['source'] ?? 'manual_admin',
                'proof_file' => $proofPath,
                'proof_mime' => $proofMime,
                'proof_size' => $proofSize,
                'proof_sha256' => $proofSha256,
                'is_duplicate_suspect' => $isDuplicate,
                'status' => 'success',
                'verified_at' => $verifiedAt,
                'verified_by' => $admin->id,
                'notes' => !empty($data['notes']) ? trim((string) $data['notes']) : 'Dicatat langsung oleh admin pengelola.',
            ]);

            $newPaidAmount = $recordedSuccess + $amount;
            $invoice->paid_amount = $newPaidAmount;
            if ($newPaidAmount >= (float) $invoice->total_amount) {
                $invoice->status = 'lunas';
                $invoice->paymentPromises()->where('status', 'aktif')->update(['status' => 'ditepati']);
            } else {
                $invoice->status = 'sebagian_dibayar';
            }
            $invoice->save();

            return $payment->fresh(['invoice.tenancy.room.property', 'verifier']);
        });
    }

    /**
     * Generate temporary signed URL (5 minutes) for admin to stream sensitive proof file safely.
     */
    public function generateSignedProofUrl(Payment $payment): ?string
    {
        if (!$payment->proof_file) {
            return null;
        }

        $exists = Storage::disk('local')->exists($payment->proof_file)
            || Storage::disk('public')->exists($payment->proof_file);

        if (!$exists) {
            return null;
        }

        return URL::temporarySignedRoute(
            'admin.payments.proof.stream',
            now()->addMinutes(5),
            ['id' => $payment->id]
        );
    }
}
