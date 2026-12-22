<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\Payment;
use App\Repositories\Contracts\PaymentRepositoryInterface;
use App\Support\DoorSearch;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class PaymentRepository implements PaymentRepositoryInterface
{
    public function getPaginated(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $query = $this->baseQuery();
        $this->applyFilters($query, $filters, includeStatus: true);

        return $query->paginate($perPage);
    }

    public function getFiltered(array $filters = []): Collection
    {
        $query = $this->baseQuery();
        $this->applyFilters($query, $filters, includeStatus: true);

        return $query->get();
    }

    public function getSummary(array $filters = []): array
    {
        $query = Payment::query();
        $this->applyFilters($query, $filters, includeStatus: false);

        return $this->aggregateSummary($query);
    }

    public function getPaginatedForTenant(string $userId, array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $query = $this->baseQuery()
            ->whereHas('invoice.tenancy', fn (Builder $tq) => $tq->where('user_id', $userId));

        if (!empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (!empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function (Builder $q) use ($search) {
                $q->where('notes', 'like', "%{$search}%")
                    ->orWhereHas('invoice', function (Builder $iq) use ($search) {
                        $iq->where('invoice_number', 'like', "%{$search}%")
                            ->orWhere('period', 'like', "%{$search}%");
                    });
            });
        }

        return $query->paginate($perPage);
    }

    public function getTenantSummary(string $userId): array
    {
        $query = Payment::query()
            ->whereHas('invoice.tenancy', fn (Builder $tq) => $tq->where('user_id', $userId));

        return $this->aggregateSummary($query);
    }

    public function findById(string $id): ?Payment
    {
        return Payment::with([
            'invoice.tenancy.room.property',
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

    private function baseQuery(): Builder
    {
        return Payment::query()
            ->with([
                'invoice.tenancy.room.property',
                'invoice.tenancy.user',
                'verifier',
            ])
            ->orderByRaw('COALESCE(verified_at, created_at) DESC')
            ->orderByDesc('created_at');
    }

    private function applyFilters(Builder $query, array $filters, bool $includeStatus = true): void
    {
        if ($includeStatus && !empty($filters['status'])) {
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

        if (!empty($filters['tenancy_id'])) {
            $tenancyId = $filters['tenancy_id'];
            $query->whereHas('invoice', fn (Builder $iq) => $iq->where('tenancy_id', $tenancyId));
        }

        if (!empty($filters['property_id'])) {
            $propertyId = $filters['property_id'];
            $query->whereHas('invoice.tenancy.room', fn (Builder $rq) => $rq->where('property_id', $propertyId));
        }

        $year = isset($filters['year']) && $filters['year'] !== '' ? (int) $filters['year'] : 0;
        $month = isset($filters['month']) && $filters['month'] !== '' ? (int) $filters['month'] : 0;

        if ($year > 0) {
            $query->where(function (Builder $dq) use ($year) {
                $dq->where(fn (Builder $a) => $a->whereNotNull('verified_at')->whereYear('verified_at', $year))
                    ->orWhere(fn (Builder $b) => $b->whereNull('verified_at')->whereYear('created_at', $year));
            });
        }

        if ($month > 0) {
            $query->where(function (Builder $dq) use ($month) {
                $dq->where(fn (Builder $a) => $a->whereNotNull('verified_at')->whereMonth('verified_at', $month))
                    ->orWhere(fn (Builder $b) => $b->whereNull('verified_at')->whereMonth('created_at', $month));
            });
        }

        if (!empty($filters['date_from'])) {
            $from = (string) $filters['date_from'];
            $query->where(function (Builder $dq) use ($from) {
                $dq->where(fn (Builder $a) => $a->whereNotNull('verified_at')->whereDate('verified_at', '>=', $from))
                    ->orWhere(fn (Builder $b) => $b->whereNull('verified_at')->whereDate('created_at', '>=', $from));
            });
        }

        if (!empty($filters['date_to'])) {
            $to = (string) $filters['date_to'];
            $query->where(function (Builder $dq) use ($to) {
                $dq->where(fn (Builder $a) => $a->whereNotNull('verified_at')->whereDate('verified_at', '<=', $to))
                    ->orWhere(fn (Builder $b) => $b->whereNull('verified_at')->whereDate('created_at', '<=', $to));
            });
        }

        if (!empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function (Builder $q) use ($search) {
                $q->where('gateway_transaction_id', 'like', "%{$search}%")
                    ->orWhere('proof_sha256', 'like', "%{$search}%")
                    ->orWhere('notes', 'like', "%{$search}%")
                    ->orWhereHas('invoice', function (Builder $iq) use ($search) {
                        $iq->where('invoice_number', 'like', "%{$search}%")
                            ->orWhere('period', 'like', "%{$search}%")
                            ->orWhereHas('tenancy', function (Builder $tq) use ($search) {
                                $tq->where('tenant_name', 'like', "%{$search}%")
                                    ->orWhere('tenant_phone', 'like', "%{$search}%")
                                    ->orWhereHas('room', fn (Builder $rq) => DoorSearch::applyRoomConstraint($rq, $search, includeProperty: true));
                            });
                    });
            });
        }
    }

    /**
     * @return array<string, int|float>
     */
    private function aggregateSummary(Builder $query): array
    {
        $rows = $query->select(
            'status',
            DB::raw('COUNT(*) as cnt'),
            DB::raw('COALESCE(SUM(amount), 0) as total_amount')
        )
            ->groupBy('status')
            ->get()
            ->keyBy('status');

        $successCount = (int) ($rows['success']->cnt ?? 0);
        $pendingCount = (int) ($rows['pending']->cnt ?? 0);
        $failedCount = (int) ($rows['failed']->cnt ?? 0);

        return [
            'total_count' => $successCount + $pendingCount + $failedCount,
            'success_count' => $successCount,
            'success_amount' => (float) ($rows['success']->total_amount ?? 0),
            'pending_count' => $pendingCount,
            'pending_amount' => (float) ($rows['pending']->total_amount ?? 0),
            'failed_count' => $failedCount,
            'failed_amount' => (float) ($rows['failed']->total_amount ?? 0),
        ];
    }
}
