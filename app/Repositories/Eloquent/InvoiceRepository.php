<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Payment;
use App\Models\PaymentPromise;
use App\Repositories\Contracts\InvoiceRepositoryInterface;
use App\Support\DoorSearch;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class InvoiceRepository implements InvoiceRepositoryInterface
{
    public function getPaginated(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        // Auto-expire overdue active promises
        PaymentPromise::where('status', 'aktif')
            ->whereDate('promised_date', '<', Carbon::today())
            ->whereHas('invoice', fn ($q) => $q->where('status', '!=', 'lunas'))
            ->update(['status' => 'diingkari']);

        $query = Invoice::with(['tenancy.room.property', 'tenancy.room.owner', 'items', 'activePromise', 'paymentPromises']);

        if (!empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (!empty($filters['period'])) {
            $query->where('period', $filters['period']);
        }

        if (!empty($filters['tenancy_id'])) {
            $query->where('tenancy_id', $filters['tenancy_id']);
        }

        if (!empty($filters['property_id'])) {
            $propertyId = $filters['property_id'];
            $query->whereHas('tenancy.room', fn ($rq) => $rq->where('property_id', $propertyId));
        }

        if (!empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('invoice_number', 'like', "%{$search}%")
                    ->orWhere('period', 'like', "%{$search}%")
                    ->orWhereHas('tenancy', function ($tq) use ($search) {
                        $tq->where('tenant_name', 'like', "%{$search}%")
                            ->orWhere('tenant_phone', 'like', "%{$search}%")
                            ->orWhereHas('room', fn ($rq) => DoorSearch::applyRoomConstraint($rq, $search, includeProperty: true));
                    });
            });
        }

        return $query->orderBy('created_at', 'desc')->paginate($perPage);
    }

    public function findById(string $id): ?Invoice
    {
        return Invoice::with(['tenancy.room.property', 'tenancy.room.owner', 'items', 'activePromise', 'paymentPromises', 'payments.verifier'])->find($id);
    }

    public function create(array $data, array $items = []): Invoice
    {
        return DB::transaction(function () use ($data, $items) {
            if (!empty($data['due_date'])) {
                $baseDue = Carbon::parse($data['due_date']);
                $data['due_date_2'] = $data['due_date_2'] ?? $baseDue->copy()->addDays(3)->toDateString();
                $data['due_date_3'] = $data['due_date_3'] ?? $baseDue->copy()->addDays(7)->toDateString();
            }

            $invoice = Invoice::create($data);

            foreach ($items as $item) {
                InvoiceItem::create([
                    'invoice_id' => $invoice->id,
                    'description' => $item['description'],
                    'amount' => $item['amount'],
                    'item_type' => $item['item_type'] ?? 'sewa',
                ]);
            }

            return $invoice->fresh(['items', 'tenancy.room.owner', 'activePromise', 'paymentPromises']);
        });
    }

    public function update(Invoice $invoice, array $data, array $items = []): Invoice
    {
        return DB::transaction(function () use ($invoice, $data, $items) {
            $invoice->update($data);

            if (!empty($items)) {
                $invoice->items()->delete();
                foreach ($items as $item) {
                    InvoiceItem::create([
                        'invoice_id' => $invoice->id,
                        'description' => $item['description'],
                        'amount' => $item['amount'],
                        'item_type' => $item['item_type'] ?? 'sewa',
                    ]);
                }
            }

            return $invoice->fresh(['items', 'tenancy.room.owner', 'activePromise', 'paymentPromises']);
        });
    }

    public function updateStatus(Invoice $invoice, string $status, ?string $verifiedBy = null): Invoice
    {
        return DB::transaction(function () use ($invoice, $status, $verifiedBy) {
            $lockedInvoice = Invoice::query()->lockForUpdate()->find($invoice->id) ?? $invoice;
            $data = ['status' => $status];

            if ($status === 'lunas') {
                $recordedSuccess = (float) Payment::where('invoice_id', $lockedInvoice->id)
                    ->where('status', 'success')
                    ->sum('amount');
                $remaining = max(0.0, (float) $lockedInvoice->total_amount - $recordedSuccess);

                Payment::where('invoice_id', $lockedInvoice->id)
                    ->where('status', 'pending')
                    ->update([
                        'status' => 'failed',
                        'verified_at' => now(),
                        'verified_by' => $verifiedBy,
                        'reject_reason' => 'Ditutup otomatis karena tagihan ditandai lunas oleh admin.',
                    ]);

                if ($remaining > 0.0) {
                    Payment::create([
                        'invoice_id' => $lockedInvoice->id,
                        'amount' => $remaining,
                        'method' => 'manual_transfer',
                        'source' => 'manual_admin',
                        'status' => 'success',
                        'verified_at' => now(),
                        'verified_by' => $verifiedBy,
                        'notes' => 'Ditandai lunas oleh admin pengelola.',
                    ]);
                }

                $data['paid_amount'] = max((float) $lockedInvoice->total_amount, $recordedSuccess + $remaining);
                $lockedInvoice->paymentPromises()->where('status', 'aktif')->update(['status' => 'ditepati']);
            } elseif ($status === 'belum_bayar') {
                $manualPayments = Payment::where('invoice_id', $lockedInvoice->id)
                    ->where('source', 'manual_admin')
                    ->get();
                if ($manualPayments->isNotEmpty()) {
                    foreach ($manualPayments as $manualPayment) {
                        $manualPayment->delete();
                    }
                }
                $remainingSuccess = (float) Payment::where('invoice_id', $lockedInvoice->id)
                    ->where('status', 'success')
                    ->sum('amount');
                $data['paid_amount'] = $remainingSuccess;
                if ($remainingSuccess >= (float) $lockedInvoice->total_amount && (float) $lockedInvoice->total_amount > 0) {
                    $data['status'] = 'lunas';
                } elseif ($remainingSuccess > 0.0) {
                    $data['status'] = 'sebagian_dibayar';
                }
            }

            $lockedInvoice->update($data);

            return $lockedInvoice->fresh(['items', 'tenancy.room.property', 'tenancy.room.owner', 'activePromise', 'paymentPromises', 'payments.verifier']);
        });
    }

    public function delete(Invoice $invoice): bool
    {
        return (bool) $invoice->delete();
    }

    public function generateInvoiceNumber(string $period): string
    {
        $cleanedPeriod = str_replace('-', '', $period);
        $count = Invoice::withTrashed()->where('period', $period)->count() + 1;
        $random = strtoupper(Str::random(3));
        return sprintf("INV-%s-%04d-%s", $cleanedPeriod, $count, $random);
    }
}
