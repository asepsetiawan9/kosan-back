<?php

declare(strict_types=1);

namespace App\Services;

use App\Exports\FinancialReportExport;
use App\Models\Invoice;
use App\Models\Owner;
use App\Models\Payment;
use App\Models\Room;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ReportService
{
    /**
     * Get complete financial summary (cash-basis) for specified month and year.
     *
     * @return array<string, mixed>
     */
    public function getFinancialSummary(?int $month = null, ?int $year = null): array
    {
        $selectedYear = $year ?? (int) Carbon::now()->format('Y');
        $selectedMonth = $month ?? (int) Carbon::now()->format('m');

        // Query successful payments in target period (Cash-In)
        $paymentsQuery = Payment::with(['invoice.tenancy.room', 'invoice.items'])
            ->where('status', 'success')
            ->whereYear('created_at', $selectedYear);

        if ($selectedMonth > 0) {
            $paymentsQuery->whereMonth('created_at', $selectedMonth);
        }

        $payments = $paymentsQuery->latest()->get();

        $totalIncome = (float) $payments->sum('amount');

        // Category breakdown calculation
        $breakdown = [
            'sewa' => 0.0,
            'deposit' => 0.0,
            'listrik' => 0.0,
            'air' => 0.0,
            'denda' => 0.0,
            'lain_lain' => 0.0,
        ];

        foreach ($payments as $payment) {
            $invoice = $payment->invoice;
            $paidAmount = (float) $payment->amount;

            if ($invoice && $invoice->items && $invoice->items->isNotEmpty() && (float) $invoice->total_amount > 0) {
                $invoiceTotal = (float) $invoice->total_amount;
                foreach ($invoice->items as $item) {
                    $itemRatio = (float) $item->amount / $invoiceTotal;
                    $itemShare = $paidAmount * $itemRatio;
                    $type = $item->item_type ?? 'sewa';
                    if (isset($breakdown[$type])) {
                        $breakdown[$type] += $itemShare;
                    } else {
                        $breakdown['lain_lain'] += $itemShare;
                    }
                }
            } else {
                $breakdown['sewa'] += $paidAmount;
            }
        }

        $categoryData = [];
        $labels = [
            'sewa' => 'Sewa Kamar',
            'deposit' => 'Uang Jaminan (Deposit)',
            'listrik' => 'Biaya Listrik',
            'air' => 'Biaya Air Bersih',
            'denda' => 'Denda Keterlambatan',
            'lain_lain' => 'Lain-lain',
        ];

        foreach ($breakdown as $key => $amount) {
            $percentage = $totalIncome > 0 ? round(($amount / $totalIncome) * 100, 1) : 0;
            $categoryData[] = [
                'type' => $key,
                'name' => $labels[$key] ?? ucfirst($key),
                'amount' => round($amount, 2),
                'percentage' => $percentage,
            ];
        }

        // Pending receivables (Invoices not yet paid)
        $pendingReceivables = (float) Invoice::whereIn('status', ['belum_bayar', 'sebagian_dibayar', 'terlambat'])
            ->with(['payments'])
            ->get()
            ->sum(function (Invoice $inv) {
                if ((float) $inv->paid_amount > 0) {
                    return (float) $inv->remaining_amount;
                }
                $paidFromPayments = (float) $inv->payments->where('status', 'success')->sum('amount');
                $remaining = (float) $inv->total_amount - $paidFromPayments;
                return max(0.0, $remaining);
            });

        // Occupancy calculation
        $totalRooms = Room::where('status', '!=', 'maintenance')->count();
        $occupiedRooms = Room::where('status', 'terisi')->count();
        $occupancyRate = $totalRooms > 0 ? round(($occupiedRooms / $totalRooms) * 100, 1) : 0.0;

        // Cash flow trend for the last 6 months
        $trend = $this->calculateSixMonthTrend($selectedYear, $selectedMonth);

        $periodLabel = $selectedMonth > 0
            ? Carbon::createFromDate($selectedYear, $selectedMonth, 1)->translatedFormat('F Y')
            : "Tahun {$selectedYear}";

        return [
            'period' => [
                'month' => $selectedMonth,
                'year' => $selectedYear,
                'label' => $periodLabel,
            ],
            'metrics' => [
                'total_income' => $totalIncome,
                'pending_receivables' => $pendingReceivables,
                'occupancy_rate' => $occupancyRate,
                'total_rooms' => $totalRooms,
                'occupied_rooms' => $occupiedRooms,
            ],
            'category_breakdown' => $categoryData,
            'cashflow_trend' => $trend,
            'transactions_count' => $payments->count(),
        ];
    }

    /**
     * Export report to PDF.
     */
    public function exportPdf(?int $month = null, ?int $year = null): \Barryvdh\DomPDF\PDF
    {
        $summary = $this->getFinancialSummary($month, $year);

        $payments = Payment::with(['invoice.tenancy.room'])
            ->where('status', 'success')
            ->whereYear('created_at', $summary['period']['year']);

        if ($summary['period']['month'] > 0) {
            $payments->whereMonth('created_at', $summary['period']['month']);
        }

        $transactions = $payments->latest()->get();

        return Pdf::loadView('pdf.financial_report', [
            'period_label' => $summary['period']['label'],
            'total_income' => $summary['metrics']['total_income'],
            'pending_receivables' => $summary['metrics']['pending_receivables'],
            'occupancy_rate' => $summary['metrics']['occupancy_rate'],
            'category_breakdown' => $summary['category_breakdown'],
            'transactions' => $transactions,
            'printed_at' => Carbon::now()->translatedFormat('d F Y H:i'),
        ])->setPaper('a4', 'portrait');
    }

    /**
     * Export report to Excel.
     */
    public function exportExcel(?int $month = null, ?int $year = null): BinaryFileResponse
    {
        $summary = $this->getFinancialSummary($month, $year);

        $payments = Payment::with(['invoice.tenancy.room'])
            ->where('status', 'success')
            ->whereYear('created_at', $summary['period']['year']);

        if ($summary['period']['month'] > 0) {
            $payments->whereMonth('created_at', $summary['period']['month']);
        }

        $transactions = $payments->latest()->get();

        $rows = $transactions->map(function ($trx) {
            return [
                'created_at' => $trx->created_at,
                'invoice_number' => $trx->invoice->invoice_number ?? '-',
                'tenant_name' => $trx->invoice->tenancy->tenant_name ?? '-',
                'room_number' => $trx->invoice->tenancy->room->room_number ?? '-',
                'method' => $trx->method === 'gateway' ? 'Gateway (' . strtoupper($trx->gateway_provider ?? 'Auto') . ')' : 'Transfer Manual',
                'status' => $trx->status,
                'amount' => $trx->amount,
            ];
        });

        $fileName = 'laporan-keuangan-' . StrSlug($summary['period']['label']) . '.xlsx';

        return Excel::download(new FinancialReportExport(collect($rows)), $fileName);
    }

    /**
     * Laporan per Pemilik (Okupansi, Tagihan, Tertagih, Belum Tertagih per pemilik & rincian kamar).
     *
     * @return array<string, mixed>
     */
    public function getOwnersReport(?int $month = null, ?int $year = null, ?string $ownerId = null): array
    {
        $selectedYear = $year ?? (int) Carbon::now()->format('Y');
        $selectedMonth = $month ?? (int) Carbon::now()->format('m');
        $periodPrefix = $selectedMonth > 0
            ? sprintf('%04d-%02d', $selectedYear, $selectedMonth)
            : sprintf('%04d-', $selectedYear);

        $ownersQuery = Owner::with(['rooms.property', 'rooms.activeTenancy', 'rooms.tenancies.invoices']);
        if (!empty($ownerId)) {
            $ownersQuery->where('id', $ownerId);
        }
        $owners = $ownersQuery->orderBy('name', 'asc')->get();

        $ownersList = [];
        $grandTotalInvoiced = 0.0;
        $grandTotalCollected = 0.0;
        $grandTotalUncollected = 0.0;

        foreach ($owners as $owner) {
            $roomItems = [];
            $ownerInvoiced = 0.0;
            $ownerCollected = 0.0;
            $ownerUncollected = 0.0;

            foreach ($owner->rooms as $room) {
                $invoices = $room->tenancies
                    ->flatMap(fn ($t) => $t->invoices)
                    ->filter(fn (Invoice $inv) => str_starts_with((string) $inv->period, $periodPrefix) && $inv->status !== 'dibatalkan');

                $roomInvoiced = (float) $invoices->sum('total_amount');
                $roomCollected = (float) $invoices->sum(function (Invoice $inv) {
                    return $inv->status === 'lunas' ? (float) $inv->total_amount : (float) $inv->paid_amount;
                });
                $roomUncollected = max(0.0, $roomInvoiced - $roomCollected);

                $ownerInvoiced += $roomInvoiced;
                $ownerCollected += $roomCollected;
                $ownerUncollected += $roomUncollected;

                $roomItems[] = [
                    'room_id' => $room->id,
                    'room_number' => $room->room_number,
                    'room_name' => $room->name,
                    'property_name' => $room->property?->name,
                    'status' => $room->status,
                    'base_price' => (float) $room->base_price,
                    'tenant_name' => $room->activeTenancy?->tenant_name,
                    'invoiced' => $roomInvoiced,
                    'collected' => $roomCollected,
                    'uncollected' => $roomUncollected,
                ];
            }

            $totalRooms = $owner->rooms->count();
            $occupiedRooms = $owner->rooms->where('status', 'terisi')->count();
            $availableRooms = $owner->rooms->where('status', 'kosong')->count();
            $occupancyRate = $totalRooms > 0 ? round(($occupiedRooms / $totalRooms) * 100, 1) : 0.0;

            $grandTotalInvoiced += $ownerInvoiced;
            $grandTotalCollected += $ownerCollected;
            $grandTotalUncollected += $ownerUncollected;

            $ownersList[] = [
                'owner_id' => $owner->id,
                'owner_name' => $owner->name,
                'owner_phone' => $owner->phone,
                'bank_name' => $owner->bank_name,
                'bank_account_number' => $owner->bank_account_number,
                'bank_account_holder' => $owner->bank_account_holder,
                'total_rooms' => $totalRooms,
                'occupied_rooms' => $occupiedRooms,
                'available_rooms' => $availableRooms,
                'occupancy_rate' => $occupancyRate,
                'total_invoiced' => $ownerInvoiced,
                'total_collected' => $ownerCollected,
                'total_uncollected' => $ownerUncollected,
                'rooms' => $roomItems,
            ];
        }

        return [
            'period_prefix' => $periodPrefix,
            'summary' => [
                'owners_count' => count($ownersList),
                'total_invoiced' => $grandTotalInvoiced,
                'total_collected' => $grandTotalCollected,
                'total_uncollected' => $grandTotalUncollected,
            ],
            'owners' => $ownersList,
        ];
    }

    /**
     * Laporan Tagihan yang Belum Tertagih (Uncollected / Piutang & Aging).
     *
     * @return array<string, mixed>
     */
    public function getUncollectedReport(
        ?int $month = null,
        ?int $year = null,
        ?string $ownerId = null,
        ?string $propertyId = null
    ): array {
        $query = Invoice::with(['tenancy.room.owner', 'tenancy.room.property', 'activePromise'])
            ->whereIn('status', ['belum_bayar', 'sebagian_dibayar', 'terlambat']);

        if ($year !== null && $month !== null && $month > 0) {
            $period = sprintf('%04d-%02d', $year, $month);
            $query->where('period', $period);
        } elseif ($year !== null) {
            $query->where('period', 'like', "{$year}-%");
        }

        if (!empty($ownerId)) {
            $query->whereHas('tenancy.room', fn ($q) => $q->where('owner_id', $ownerId));
        }

        if (!empty($propertyId)) {
            $query->whereHas('tenancy.room', fn ($q) => $q->where('property_id', $propertyId));
        }

        $invoices = $query->orderBy('due_date', 'asc')->get();
        $today = Carbon::today();

        $agingBuckets = [
            '0_7' => 0.0,
            '8_30' => 0.0,
            '31_60' => 0.0,
            'gt_60' => 0.0,
        ];

        $items = [];
        $totalOutstanding = 0.0;

        foreach ($invoices as $inv) {
            $remaining = (float) $inv->remaining_amount;
            $totalOutstanding += $remaining;

            $dueDate = $inv->due_date ? Carbon::parse($inv->due_date)->startOfDay() : $today;
            $daysOverdue = $today->greaterThan($dueDate) ? (int) $dueDate->diffInDays($today) : 0;

            if ($daysOverdue <= 7) {
                $bucket = '0_7';
                $bucketLabel = '0–7 Hari';
            } elseif ($daysOverdue <= 30) {
                $bucket = '8_30';
                $bucketLabel = '8–30 Hari';
            } elseif ($daysOverdue <= 60) {
                $bucket = '31_60';
                $bucketLabel = '31–60 Hari';
            } else {
                $bucket = 'gt_60';
                $bucketLabel = '>60 Hari';
            }

            $agingBuckets[$bucket] += $remaining;

            $room = $inv->tenancy?->room;
            $items[] = [
                'id' => $inv->id,
                'invoice_number' => $inv->invoice_number,
                'period' => $inv->period,
                'status' => $inv->status,
                'due_date' => $inv->due_date?->format('Y-m-d'),
                'due_date_2' => $inv->due_date_2?->format('Y-m-d'),
                'due_date_3' => $inv->due_date_3?->format('Y-m-d'),
                'due_stage' => $inv->due_stage,
                'days_overdue' => $daysOverdue,
                'aging_bucket' => $bucketLabel,
                'total_amount' => (float) $inv->total_amount,
                'paid_amount' => (float) $inv->paid_amount,
                'remaining_amount' => $remaining,
                'tenant_name' => $inv->tenancy?->tenant_name,
                'tenant_phone' => $inv->tenancy?->tenant_phone,
                'room_number' => $room?->room_number,
                'property_name' => $room?->property?->name,
                'owner_name' => $room?->owner?->name,
                'promised_date' => $inv->activePromise?->promised_date?->format('Y-m-d'),
            ];
        }

        return [
            'summary' => [
                'invoices_count' => count($items),
                'total_outstanding' => $totalOutstanding,
                'aging_buckets' => $agingBuckets,
            ],
            'items' => $items,
        ];
    }

    /**
     * Laporan Tagihan Tertagih (Collected / Lunas).
     *
     * @return array<string, mixed>
     */
    public function getCollectedReport(
        ?int $month = null,
        ?int $year = null,
        ?string $ownerId = null,
        ?string $propertyId = null
    ): array {
        $baseQuery = Invoice::with(['tenancy.room.owner', 'tenancy.room.property', 'payments'])
            ->where('status', '!=', 'dibatalkan');

        if ($year !== null && $month !== null && $month > 0) {
            $period = sprintf('%04d-%02d', $year, $month);
            $baseQuery->where('period', $period);
        } elseif ($year !== null) {
            $baseQuery->where('period', 'like', "{$year}-%");
        }

        if (!empty($ownerId)) {
            $baseQuery->whereHas('tenancy.room', fn ($q) => $q->where('owner_id', $ownerId));
        }

        if (!empty($propertyId)) {
            $baseQuery->whereHas('tenancy.room', fn ($q) => $q->where('property_id', $propertyId));
        }

        $allInvoices = $baseQuery->orderBy('updated_at', 'desc')->get();
        $totalInvoicedInPeriod = (float) $allInvoices->sum('total_amount');

        $collectedInvoices = $allInvoices->filter(
            fn (Invoice $inv) => $inv->status === 'lunas' || (float) $inv->paid_amount > 0
        );

        $items = [];
        $totalCollected = 0.0;

        foreach ($collectedInvoices as $inv) {
            $collectedAmount = $inv->status === 'lunas'
                ? (float) $inv->total_amount
                : (float) $inv->paid_amount;
            $totalCollected += $collectedAmount;

            $lastSuccessPayment = $inv->payments
                ->where('status', 'success')
                ->sortByDesc('created_at')
                ->first();

            $room = $inv->tenancy?->room;
            $items[] = [
                'id' => $inv->id,
                'invoice_number' => $inv->invoice_number,
                'period' => $inv->period,
                'status' => $inv->status,
                'total_amount' => (float) $inv->total_amount,
                'collected_amount' => $collectedAmount,
                'paid_at' => $lastSuccessPayment?->created_at?->format('Y-m-d') ?? $inv->updated_at?->format('Y-m-d'),
                'payment_method' => $lastSuccessPayment?->method ?? 'admin_manual',
                'tenant_name' => $inv->tenancy?->tenant_name,
                'tenant_phone' => $inv->tenancy?->tenant_phone,
                'room_number' => $room?->room_number,
                'property_name' => $room?->property?->name,
                'owner_name' => $room?->owner?->name,
            ];
        }

        $collectionRate = $totalInvoicedInPeriod > 0
            ? round(($totalCollected / $totalInvoicedInPeriod) * 100, 1)
            : 0.0;

        return [
            'summary' => [
                'invoices_count' => count($items),
                'total_collected' => $totalCollected,
                'total_invoiced' => $totalInvoicedInPeriod,
                'collection_rate' => $collectionRate,
            ],
            'items' => $items,
        ];
    }

    /**
     * Calculate 6-month historical cash flow trend.
     *
     * @return array<int, array<string, mixed>>
     */
    private function calculateSixMonthTrend(int $endYear, int $endMonth): array
    {
        $trend = [];
        $baseDate = Carbon::createFromDate($endYear, $endMonth, 1)->startOfMonth();

        for ($i = 5; $i >= 0; $i--) {
            $target = (clone $baseDate)->subMonths($i);
            $y = (int) $target->format('Y');
            $m = (int) $target->format('m');

            $income = (float) Payment::where('status', 'success')
                ->whereYear('created_at', $y)
                ->whereMonth('created_at', $m)
                ->sum('amount');

            $invoicesIssued = (float) Invoice::whereYear('created_at', $y)
                ->whereMonth('created_at', $m)
                ->sum('total_amount');

            $trend[] = [
                'month' => $target->translatedFormat('M Y'),
                'short_month' => $target->translatedFormat('M'),
                'income' => $income,
                'invoiced' => $invoicesIssued,
            ];
        }

        return $trend;
    }
}

function StrSlug(string $title): string
{
    return strtolower(trim((string) preg_replace('/[^A-Za-z0-9-]+/', '-', $title)));
}
