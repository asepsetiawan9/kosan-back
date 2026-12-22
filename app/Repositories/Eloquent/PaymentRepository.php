<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\Payment;
use App\Repositories\Contracts\PaymentRepositoryInterface;
use App\Support\DoorSearch;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;

class PaymentRepository implements PaymentRepositoryInterface
{
    public function getPaginated(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $query = Payment::query()->with([
            'invoice.tenancy.room.property',
            'invoice.tenancy.user',
            'verifier',
        ])->latest();

        if (!empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (!empty($filters['method'])) {
            $query->where('method', $filters['method']);
        }

        if (!empty($filters['source'])) {
            $query->where('source', $filters['source']);
        }

        if (isset($filters['is_duplicate_suspect']) && $filters['is_duplicate_suspect'] !== '' && $filters['is_duplicate_suspect'] !== 'all') {
            $query->where('is_duplicate_suspect', filter_var($filters['is_duplicate_suspect'], FILTER_VALIDATE_BOOLEAN));
        }

        if (!empty($filters['invoice_id'])) {
            $query->where('invoice_id', $filters['invoice_id']);
        }

        if (!empty($filters['property_id'])) {
            $propertyId = $filters['property_id'];
            $query->whereHas('invoice.tenancy.room', fn ($rq) => $rq->where('property_id', $propertyId));
        }

        if (!empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('gateway_transaction_id', 'like', "%{$search}%")
                    ->orWhere('proof_sha256', 'like', "%{$search}%")
                    ->orWhereHas('invoice', function ($iq) use ($search) {
                        $iq->where('invoice_number', 'like', "%{$search}%")
                            ->orWhereHas('tenancy', function ($tq) use ($search) {
                                $tq->where('tenant_name', 'like', "%{$search}%")
                                    ->orWhere('tenant_phone', 'like', "%{$search}%")
                                    ->orWhereHas('room', fn ($rq) => DoorSearch::applyRoomConstraint($rq, $search, includeProperty: true));
                            });
                    });
            });
        }

        return $query->paginate($perPage);
    }

    public function findById(string $id): ?Payment
    {
        return Payment::with([
            'invoice.tenancy.room',
            'invoice.tenancy.user',
            'verifier',
        ])->find($id);
    }

    public function findByGatewayTransactionId(string $provider, string $transactionId): ?Payment
    {
        return Payment::with(['invoice.tenancy.user', 'invoice.tenancy.room'])
            ->where('gateway_provider', $provider)
            ->where('gateway_transaction_id', $transactionId)
            ->first();
    }

    public function create(array $data): Payment
    {
        return Payment::create($data);
    }

    public function update(Payment $payment, array $data): bool
    {
        return $payment->update($data);
    }

    public function getByInvoiceId(string $invoiceId): Collection
    {
        return Payment::with('verifier')
            ->where('invoice_id', $invoiceId)
            ->latest()
            ->get();
    }

    public function getPendingWaPaymentsCount(): int
    {
        return Payment::where('status', 'pending')
            ->where('source', 'whatsapp')
            ->count();
    }

    public function findByProofSha256(string $sha256): ?Payment
    {
        return Payment::where('proof_sha256', $sha256)->latest()->first();
    }
}
