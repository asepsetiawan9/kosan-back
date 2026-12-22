<?php

declare(strict_types=1);

namespace App\Services;

use App\Exports\FinancialReportExport;
use App\Exports\TabularReportExport;
use App\Models\Invoice;
use App\Models\Owner;
use App\Models\Payment;
use App\Models\Property;
use App\Models\Room;
use App\Support\DoorSearch;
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
    public function getFinancialSummary(?int $month = null, ?int $year = null, ?string $propertyId = null): array
    {
        [$selectedMonth, $selectedYear, , $periodLabel] = $this->resolvePeriod($month, $year);

        $paymentsQuery = Payment::with(['invoice.tenancy.room', 'invoice.items'])
            ->where('status', 'success');
        $this->applyEffectivePaymentDateFilter($paymentsQuery, $selectedYear, $selectedMonth);

        if (!empty($propertyId)) {
            $paymentsQuery->whereHas('invoice.tenancy.room', fn ($q) => $q->where('property_id', $propertyId));
        }

        $payments = $paymentsQuery->latest()->get();
        $totalIncome = (float) $payments->sum('amount');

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
                    $itemShare = $paidAmount * ((float) $item->amount / $invoiceTotal);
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

        $labels = [
            'sewa' => 'Sewa Kamar',
            'deposit' => 'Uang Jaminan (Deposit)',
            'listrik' => 'Biaya Listrik',
            'air' => 'Biaya Air Bersih',
            'denda' => 'Denda Keterlambatan',
            'lain_lain' => 'Lain-lain',
        ];

        $categoryData = [];
        foreach ($breakdown as $key => $amount) {
            $percentage = $totalIncome > 0 ? round(($amount / $totalIncome) * 100, 1) : 0;
            $categoryData[] = [
                'type' => $key,
                'name' => $labels[$key] ?? ucfirst($key),
                'amount' => round($amount, 2),
                'percentage' => $percentage,
            ];
        }

        $receivablesQuery = Invoice::whereIn('status', ['belum_bayar', 'sebagian_dibayar', 'terlambat'])
            ->with(['payments']);
        if (!empty($propertyId)) {
            $receivablesQuery->whereHas('tenancy.room', fn ($q) => $q->where('property_id', $propertyId));
        }

        $pendingReceivables = (float) $receivablesQuery->get()->sum(function (Invoice $inv) {
            if ((float) $inv->paid_amount > 0) {
                return (float) $inv->remaining_amount;
            }
            $paidFromPayments = (float) $inv->payments->where('status', 'success')->sum('amount');
            return max(0.0, (float) $inv->total_amount - $paidFromPayments);
        });

        $roomsQuery = Room::where('status', '!=', 'maintenance');
        if (!empty($propertyId)) {
            $roomsQuery->where('property_id', $propertyId);
        }
        $totalRooms = (clone $roomsQuery)->count();
        $occupiedRooms = (clone $roomsQuery)->where('status', 'terisi')->count();
        $occupancyRate = $totalRooms > 0 ? round(($occupiedRooms / $totalRooms) * 100, 1) : 0.0;

        $trendEndMonth = $selectedMonth > 0
            ? $selectedMonth
            : ($selectedYear === (int) Carbon::now()->format('Y') ? (int) Carbon::now()->format('m') : 12);
        $trend = $this->calculateSixMonthTrend($selectedYear, $trendEndMonth, $propertyId);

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
     * Laporan per Kosan / Properti (Okupansi unit/pintu, Tagihan, Tertagih, Belum Tertagih + rincian per pintu).
     *
     * @return array<string, mixed>
     */
    public function getPropertiesReport(
        ?int $month = null,
        ?int $year = null,
        ?string $propertyId = null,
        ?string $search = null
    ): array {
        [, , $periodPrefix, $periodLabel] = $this->resolvePeriod($month, $year);
        $trimmedSearch = trim((string) ($search ?? ''));

        $propertiesQuery = Property::with([
            'rooms.owner',
            'rooms.activeTenancy',
            'rooms.tenancies' => fn ($q) => $q->withTrashed()->with('invoices'),
        ]);

        if (!empty($propertyId)) {
            $propertiesQuery->where('id', $propertyId);
        }

        $properties = $propertiesQuery->orderBy('name', 'asc')->get();

        $groups = [];
        foreach ($properties as $property) {
            $propertyMatches = $trimmedSearch !== '' && $this->propertyMatchesSearch($property, $trimmedSearch);
            $aggregated = $this->aggregateRoomsForPeriod(
                $property->rooms,
                $periodPrefix,
                $trimmedSearch !== '' ? $trimmedSearch : null,
                $propertyMatches
            );

            if ($trimmedSearch !== '' && !$propertyMatches && $aggregated['total_rooms'] === 0) {
                continue;
            }

            $collectionRate = $aggregated['invoiced'] > 0
                ? round(($aggregated['collected'] / $aggregated['invoiced']) * 100, 1)
                : 0.0;

            $groups[] = [
                'property_id' => $property->id,
                'property_name' => $property->name,
                'address' => $property->address,
                'city' => $property->city,
                'owner_name' => $property->owner_name,
                'owner_phone' => $property->owner_phone,
                'total_rooms' => $aggregated['total_rooms'],
                'occupied_rooms' => $aggregated['occupied_rooms'],
                'available_rooms' => $aggregated['available_rooms'],
                'maintenance_rooms' => $aggregated['maintenance_rooms'],
                'occupancy_rate' => $aggregated['occupancy_rate'],
                'total_invoiced' => $aggregated['invoiced'],
                'total_collected' => $aggregated['collected'],
                'total_uncollected' => $aggregated['uncollected'],
                'collection_rate' => $collectionRate,
                'rooms' => $aggregated['rows'],
            ];
        }

        if (empty($propertyId)) {
            $unassignedRooms = Room::with([
                'owner',
                'activeTenancy',
                'tenancies' => fn ($q) => $q->withTrashed()->with('invoices'),
            ])
                ->whereNull('property_id')
                ->orderBy('room_number', 'asc')
                ->get();

            if ($unassignedRooms->isNotEmpty()) {
                $aggregated = $this->aggregateRoomsForPeriod(
                    $unassignedRooms,
                    $periodPrefix,
                    $trimmedSearch !== '' ? $trimmedSearch : null,
                    false
                );

                if ($trimmedSearch === '' || $aggregated['total_rooms'] > 0) {
                    $collectionRate = $aggregated['invoiced'] > 0
                        ? round(($aggregated['collected'] / $aggregated['invoiced']) * 100, 1)
                        : 0.0;

                    $groups[] = [
                        'property_id' => 'unassigned',
                        'property_name' => 'Kamar Tanpa Properti',
                        'address' => null,
                        'city' => null,
                        'owner_name' => null,
                        'owner_phone' => null,
                        'total_rooms' => $aggregated['total_rooms'],
                        'occupied_rooms' => $aggregated['occupied_rooms'],
                        'available_rooms' => $aggregated['available_rooms'],
                        'maintenance_rooms' => $aggregated['maintenance_rooms'],
                        'occupancy_rate' => $aggregated['occupancy_rate'],
                        'total_invoiced' => $aggregated['invoiced'],
                        'total_collected' => $aggregated['collected'],
                        'total_uncollected' => $aggregated['uncollected'],
                        'collection_rate' => $collectionRate,
                        'rooms' => $aggregated['rows'],
                    ];
                }
            }
        }

        $totalRooms = array_sum(array_column($groups, 'total_rooms'));
        $occupiedRooms = array_sum(array_column($groups, 'occupied_rooms'));
        $availableRooms = array_sum(array_column($groups, 'available_rooms'));
        $maintenanceRooms = array_sum(array_column($groups, 'maintenance_rooms'));
        $rentableRooms = $totalRooms - $maintenanceRooms;
        $grandInvoiced = (float) array_sum(array_column($groups, 'total_invoiced'));
        $grandCollected = (float) array_sum(array_column($groups, 'total_collected'));
        $grandUncollected = (float) array_sum(array_column($groups, 'total_uncollected'));

        return [
            'period_prefix' => $periodPrefix,
            'period_label' => $periodLabel,
            'summary' => [
                'properties_count' => count($groups),
                'total_rooms' => $totalRooms,
                'occupied_rooms' => $occupiedRooms,
                'available_rooms' => $availableRooms,
                'maintenance_rooms' => $maintenanceRooms,
                'occupancy_rate' => $rentableRooms > 0 ? round(($occupiedRooms / $rentableRooms) * 100, 1) : 0.0,
                'total_invoiced' => $grandInvoiced,
                'total_collected' => $grandCollected,
                'total_uncollected' => $grandUncollected,
                'collection_rate' => $grandInvoiced > 0 ? round(($grandCollected / $grandInvoiced) * 100, 1) : 0.0,
            ],
            'properties' => $groups,
        ];
    }

    /**
     * Laporan per Pemilik (Okupansi, Tagihan, Tertagih, Belum Tertagih per pemilik & rincian kamar).
     *
     * @return array<string, mixed>
     */
    public function getOwnersReport(
        ?int $month = null,
        ?int $year = null,
        ?string $ownerId = null,
        ?string $propertyId = null,
        ?string $search = null
    ): array {
        [, , $periodPrefix] = $this->resolvePeriod($month, $year);
        $trimmedSearch = trim((string) ($search ?? ''));

        $ownersQuery = Owner::with([
            'rooms.property',
            'rooms.owner',
            'rooms.activeTenancy',
            'rooms.tenancies' => fn ($q) => $q->withTrashed()->with('invoices'),
        ]);
        if (!empty($ownerId)) {
            $ownersQuery->where('id', $ownerId);
        }
        $owners = $ownersQuery->orderBy('name', 'asc')->get();

        $ownersList = [];
        $grandTotalInvoiced = 0.0;
        $grandTotalCollected = 0.0;
        $grandTotalUncollected = 0.0;

        foreach ($owners as $owner) {
            $rooms = $owner->rooms;
            if (!empty($propertyId)) {
                $rooms = $rooms->where('property_id', $propertyId)->values();
                if ($rooms->isEmpty()) {
                    continue;
                }
            }

            $ownerMatches = $trimmedSearch !== '' && str_contains(mb_strtolower($owner->name), mb_strtolower($trimmedSearch));
            $aggregated = $this->aggregateRoomsForPeriod(
                $rooms,
                $periodPrefix,
                $trimmedSearch !== '' ? $trimmedSearch : null,
                $ownerMatches
            );

            if ($trimmedSearch !== '' && !$ownerMatches && $aggregated['total_rooms'] === 0) {
                continue;
            }

            $grandTotalInvoiced += $aggregated['invoiced'];
            $grandTotalCollected += $aggregated['collected'];
            $grandTotalUncollected += $aggregated['uncollected'];

            $ownersList[] = [
                'owner_id' => $owner->id,
                'owner_name' => $owner->name,
                'owner_phone' => $owner->phone,
                'bank_name' => $owner->bank_name,
                'bank_account_number' => $owner->bank_account_number,
                'bank_account_holder' => $owner->bank_account_holder,
                'total_rooms' => $aggregated['total_rooms'],
                'occupied_rooms' => $aggregated['occupied_rooms'],
                'available_rooms' => $aggregated['available_rooms'],
                'occupancy_rate' => $aggregated['occupancy_rate'],
                'total_invoiced' => $aggregated['invoiced'],
                'total_collected' => $aggregated['collected'],
                'total_uncollected' => $aggregated['uncollected'],
                'rooms' => $aggregated['rows'],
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
        ?string $propertyId = null,
        ?string $search = null
    ): array {
        $query = Invoice::with(['tenancy.room.owner', 'tenancy.room.property', 'activePromise'])
            ->whereIn('status', ['belum_bayar', 'sebagian_dibayar', 'terlambat']);

        $this->applyInvoiceReportFilters($query, $month, $year, $ownerId, $propertyId, $search);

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
                'room_name' => $room?->name,
                'property_id' => $room?->property_id,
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
        ?string $propertyId = null,
        ?string $search = null
    ): array {
        $baseQuery = Invoice::with(['tenancy.room.owner', 'tenancy.room.property', 'payments'])
            ->where('status', '!=', 'dibatalkan');

        $this->applyInvoiceReportFilters($baseQuery, $month, $year, $ownerId, $propertyId, $search);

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
                ->sortByDesc(fn ($p) => $p->verified_at ?? $p->created_at)
                ->first();

            $paidAt = ($lastSuccessPayment?->verified_at ?? $lastSuccessPayment?->created_at)?->format('Y-m-d')
                ?? $inv->updated_at?->format('Y-m-d');

            $room = $inv->tenancy?->room;
            $items[] = [
                'id' => $inv->id,
                'invoice_number' => $inv->invoice_number,
                'period' => $inv->period,
                'status' => $inv->status,
                'total_amount' => (float) $inv->total_amount,
                'collected_amount' => $collectedAmount,
                'paid_at' => $paidAt,
                'payment_method' => $lastSuccessPayment?->method ?? 'admin_manual',
                'tenant_name' => $inv->tenancy?->tenant_name,
                'tenant_phone' => $inv->tenancy?->tenant_phone,
                'room_number' => $room?->room_number,
                'room_name' => $room?->name,
                'property_id' => $room?->property_id,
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
     * Export report to PDF.
     */
    public function exportPdf(
        ?int $month = null,
        ?int $year = null,
        string $type = 'cashflow',
        ?string $propertyId = null,
        ?string $ownerId = null,
        ?string $search = null
    ): \Barryvdh\DomPDF\PDF {
        $printedAt = Carbon::now()->translatedFormat('d F Y H:i');

        if ($type === 'properties') {
            $report = $this->getPropertiesReport($month, $year, $propertyId, $search);

            return Pdf::loadView('pdf.property_report', [
                'report' => $report,
                'printed_at' => $printedAt,
            ])->setPaper('a4', 'landscape');
        }

        if (in_array($type, ['owners', 'uncollected', 'collected'], true)) {
            $dataset = $this->buildTabularReportDataset($type, $month, $year, $propertyId, $ownerId, $search);

            return Pdf::loadView('pdf.collection_report', [
                'title' => $dataset['title'],
                'period_label' => $dataset['period_label'],
                'headings' => $dataset['headings'],
                'rows' => $dataset['rows'],
                'printed_at' => $printedAt,
            ])->setPaper('a4', 'landscape');
        }

        $summary = $this->getFinancialSummary($month, $year, $propertyId);

        $payments = Payment::with(['invoice.tenancy.room'])
            ->where('status', 'success');
        $this->applyEffectivePaymentDateFilter(
            $payments,
            (int) $summary['period']['year'],
            (int) $summary['period']['month']
        );

        if (!empty($propertyId)) {
            $payments->whereHas('invoice.tenancy.room', fn ($q) => $q->where('property_id', $propertyId));
        }

        return Pdf::loadView('pdf.financial_report', [
            'period_label' => $summary['period']['label'],
            'total_income' => $summary['metrics']['total_income'],
            'pending_receivables' => $summary['metrics']['pending_receivables'],
            'occupancy_rate' => $summary['metrics']['occupancy_rate'],
            'category_breakdown' => $summary['category_breakdown'],
            'transactions' => $payments->latest()->get(),
            'printed_at' => $printedAt,
        ])->setPaper('a4', 'portrait');
    }

    /**
     * Export report to Excel (.xlsx).
     */
    public function exportExcel(
        ?int $month = null,
        ?int $year = null,
        string $type = 'cashflow',
        ?string $propertyId = null,
        ?string $ownerId = null,
        ?string $search = null
    ): BinaryFileResponse {
        if ($type !== 'cashflow') {
            $dataset = $this->buildTabularReportDataset($type, $month, $year, $propertyId, $ownerId, $search);
            $fileName = $dataset['filename_prefix'] . '-' . StrSlug($dataset['period_label']) . '.xlsx';

            return Excel::download(
                new TabularReportExport(collect($dataset['rows']), $dataset['headings']),
                $fileName
            );
        }

        $summary = $this->getFinancialSummary($month, $year, $propertyId);

        $payments = Payment::with(['invoice.tenancy.room'])
            ->where('status', 'success');
        $this->applyEffectivePaymentDateFilter(
            $payments,
            (int) $summary['period']['year'],
            (int) $summary['period']['month']
        );

        if (!empty($propertyId)) {
            $payments->whereHas('invoice.tenancy.room', fn ($q) => $q->where('property_id', $propertyId));
        }

        $rows = $payments->latest()->get()->map(function ($trx) {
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
     * @return array{0: int, 1: int, 2: string, 3: string}
     */
    private function resolvePeriod(?int $month, ?int $year): array
    {
        $selectedYear = $year ?? (int) Carbon::now()->format('Y');
        $selectedMonth = $month ?? (int) Carbon::now()->format('m');
        $periodPrefix = $selectedMonth > 0
            ? sprintf('%04d-%02d', $selectedYear, $selectedMonth)
            : sprintf('%04d-', $selectedYear);
        $periodLabel = $selectedMonth > 0
            ? Carbon::createFromDate($selectedYear, $selectedMonth, 1)->translatedFormat('F Y')
            : "Tahun {$selectedYear}";

        return [$selectedMonth, $selectedYear, $periodPrefix, $periodLabel];
    }

    private function propertyMatchesSearch(Property $property, string $search): bool
    {
        $keyword = mb_strtolower($search);
        foreach ([$property->name, $property->city, $property->address, $property->owner_name] as $field) {
            if ($field !== null && str_contains(mb_strtolower((string) $field), $keyword)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Aggregate room-level occupancy and financial metrics for a period.
     *
     * @return array<string, mixed>
     */
    private function aggregateRoomsForPeriod(
        Collection $rooms,
        string $periodPrefix,
        ?string $search = null,
        bool $forceIncludeAllRooms = false
    ): array {
        $sortedRooms = $rooms->sortBy('room_number', SORT_NATURAL | SORT_FLAG_CASE)->values();
        $rows = [];
        $totalInvoiced = 0.0;
        $totalCollected = 0.0;
        $totalUncollected = 0.0;
        $occupied = 0;
        $available = 0;
        $maintenance = 0;

        foreach ($sortedRooms as $room) {
            $invoices = $room->tenancies
                ->flatMap(fn ($t) => $t->invoices)
                ->filter(fn (Invoice $inv) => str_starts_with((string) $inv->period, $periodPrefix) && $inv->status !== 'dibatalkan');

            $latestInvoice = $invoices->sortByDesc('created_at')->first();
            $roomInvoiced = (float) $invoices->sum('total_amount');
            $roomCollected = (float) $invoices->sum(function (Invoice $inv) {
                return $inv->status === 'lunas' ? (float) $inv->total_amount : (float) $inv->paid_amount;
            });
            $roomUncollected = max(0.0, $roomInvoiced - $roomCollected);

            if ($search !== null && !$forceIncludeAllRooms) {
                $kw = mb_strtolower($search);
                $matches = DoorSearch::matches("{$room->room_number} {$room->name}", $search)
                    || str_contains(mb_strtolower((string) ($room->activeTenancy?->tenant_name ?? '')), $kw)
                    || str_contains(mb_strtolower((string) ($room->activeTenancy?->tenant_phone ?? '')), $kw)
                    || str_contains(mb_strtolower((string) ($room->owner?->name ?? '')), $kw)
                    || str_contains(mb_strtolower((string) ($latestInvoice?->invoice_number ?? '')), $kw);

                if (!$matches) {
                    continue;
                }
            }

            if ($room->status === 'terisi') {
                $occupied++;
            } elseif ($room->status === 'kosong') {
                $available++;
            } elseif ($room->status === 'maintenance') {
                $maintenance++;
            }

            $totalInvoiced += $roomInvoiced;
            $totalCollected += $roomCollected;
            $totalUncollected += $roomUncollected;

            $invoiceStatus = null;
            if ($invoices->isNotEmpty()) {
                if ($roomUncollected <= 0.0) {
                    $invoiceStatus = 'lunas';
                } elseif ($invoices->contains('status', 'terlambat')) {
                    $invoiceStatus = 'terlambat';
                } elseif ($roomCollected > 0.0) {
                    $invoiceStatus = 'sebagian_dibayar';
                } else {
                    $invoiceStatus = 'belum_bayar';
                }
            }

            $rows[] = [
                'room_id' => $room->id,
                'room_number' => $room->room_number,
                'room_name' => $room->name,
                'type' => $room->type,
                'property_name' => $room->property?->name,
                'owner_name' => $room->owner?->name,
                'status' => $room->status,
                'base_price' => (float) $room->base_price,
                'tenant_name' => $room->activeTenancy?->tenant_name,
                'tenant_phone' => $room->activeTenancy?->tenant_phone,
                'invoiced' => $roomInvoiced,
                'collected' => $roomCollected,
                'uncollected' => $roomUncollected,
                'invoice_status' => $invoiceStatus,
                'invoice_number' => $latestInvoice?->invoice_number,
            ];
        }

        $totalRooms = count($rows);
        $rentableRooms = $totalRooms - $maintenance;

        return [
            'rows' => $rows,
            'total_rooms' => $totalRooms,
            'occupied_rooms' => $occupied,
            'available_rooms' => $available,
            'maintenance_rooms' => $maintenance,
            'occupancy_rate' => $rentableRooms > 0 ? round(($occupied / $rentableRooms) * 100, 1) : 0.0,
            'invoiced' => $totalInvoiced,
            'collected' => $totalCollected,
            'uncollected' => $totalUncollected,
        ];
    }

    private function applyInvoiceReportFilters(
        $query,
        ?int $month,
        ?int $year,
        ?string $ownerId,
        ?string $propertyId,
        ?string $search
    ): void {
        if ($year !== null && $month !== null && $month > 0) {
            $query->where('period', sprintf('%04d-%02d', $year, $month));
        } elseif ($year !== null) {
            $query->where('period', 'like', "{$year}-%");
        }

        if (!empty($ownerId)) {
            $query->whereHas('tenancy.room', fn ($q) => $q->where('owner_id', $ownerId));
        }

        if (!empty($propertyId)) {
            $query->whereHas('tenancy.room', fn ($q) => $q->where('property_id', $propertyId));
        }

        if (!empty($search)) {
            $trimmed = trim((string) $search);
            $query->where(function ($q) use ($trimmed) {
                $q->where('invoice_number', 'like', "%{$trimmed}%")
                    ->orWhereHas('tenancy', function ($tq) use ($trimmed) {
                        $tq->where('tenant_name', 'like', "%{$trimmed}%")
                            ->orWhere('tenant_phone', 'like', "%{$trimmed}%")
                            ->orWhereHas('room', fn ($rq) => DoorSearch::applyRoomConstraint($rq, $trimmed, includeProperty: true));
                    });
            });
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function buildTabularReportDataset(
        string $type,
        ?int $month,
        ?int $year,
        ?string $propertyId,
        ?string $ownerId,
        ?string $search
    ): array {
        [, , , $periodLabel] = $this->resolvePeriod($month, $year);

        if ($type === 'properties') {
            $report = $this->getPropertiesReport($month, $year, $propertyId, $search);
            $rows = [];
            foreach ($report['properties'] as $prop) {
                if (empty($prop['rooms'])) {
                    $rows[] = [
                        $prop['property_name'],
                        $prop['city'] ?? '-',
                        '-',
                        'Belum ada pintu',
                        '-',
                        '-',
                        $prop['owner_name'] ?? '-',
                        'Rp 0',
                        'Rp 0',
                        'Rp 0',
                    ];
                    continue;
                }

                foreach ($prop['rooms'] as $r) {
                    $rows[] = [
                        $prop['property_name'],
                        $prop['city'] ?? '-',
                        $r['room_number'],
                        $r['room_name'],
                        strtoupper((string) $r['status']),
                        $r['tenant_name'] ?? 'Kosong',
                        $r['owner_name'] ?? ($prop['owner_name'] ?? '-'),
                        'Rp ' . number_format((float) $r['invoiced'], 0, ',', '.'),
                        'Rp ' . number_format((float) $r['collected'], 0, ',', '.'),
                        'Rp ' . number_format((float) $r['uncollected'], 0, ',', '.'),
                    ];
                }
            }

            return [
                'title' => 'Laporan Kosan & Rincian Pintu',
                'period_label' => $periodLabel,
                'filename_prefix' => 'laporan-kosan',
                'headings' => [
                    'Kosan / Properti',
                    'Kota',
                    'No. Pintu',
                    'Nama Unit',
                    'Status Unit',
                    'Penghuni Aktif',
                    'Pemilik',
                    'Ditagihkan',
                    'Tertagih',
                    'Belum Tertagih',
                ],
                'rows' => $rows,
            ];
        }

        if ($type === 'owners') {
            $report = $this->getOwnersReport($month, $year, $ownerId, $propertyId, $search);
            $rows = [];
            foreach ($report['owners'] as $owner) {
                foreach ($owner['rooms'] as $r) {
                    $rows[] = [
                        $owner['owner_name'],
                        $r['property_name'] ?? '-',
                        $r['room_number'],
                        $r['tenant_name'] ?? 'Kosong',
                        strtoupper((string) $r['status']),
                        'Rp ' . number_format((float) $r['invoiced'], 0, ',', '.'),
                        'Rp ' . number_format((float) $r['collected'], 0, ',', '.'),
                        'Rp ' . number_format((float) $r['uncollected'], 0, ',', '.'),
                    ];
                }
            }

            return [
                'title' => 'Laporan per Pemilik Kamar',
                'period_label' => $periodLabel,
                'filename_prefix' => 'laporan-pemilik',
                'headings' => ['Pemilik', 'Kosan', 'No. Pintu', 'Penghuni', 'Status', 'Ditagihkan', 'Tertagih', 'Belum Tertagih'],
                'rows' => $rows,
            ];
        }

        if ($type === 'uncollected') {
            $report = $this->getUncollectedReport($month, $year, $ownerId, $propertyId, $search);
            $rows = array_map(fn ($item) => [
                $item['invoice_number'],
                $item['period'],
                $item['property_name'] ?? '-',
                $item['room_number'] ?? '-',
                $item['tenant_name'] ?? '-',
                $item['due_date'] ?? '-',
                $item['days_overdue'] . ' hari',
                'Rp ' . number_format((float) $item['remaining_amount'], 0, ',', '.'),
            ], $report['items']);

            return [
                'title' => 'Laporan Tagihan Belum Tertagih (Piutang)',
                'period_label' => $periodLabel,
                'filename_prefix' => 'laporan-belum-tertagih',
                'headings' => ['No. Tagihan', 'Periode', 'Kosan', 'No. Pintu', 'Penghuni', 'Jatuh Tempo', 'Terlambat', 'Sisa Tagihan'],
                'rows' => $rows,
            ];
        }

        $report = $this->getCollectedReport($month, $year, $ownerId, $propertyId, $search);
        $rows = array_map(fn ($item) => [
            $item['invoice_number'],
            $item['period'],
            $item['property_name'] ?? '-',
            $item['room_number'] ?? '-',
            $item['tenant_name'] ?? '-',
            $item['paid_at'] ?? '-',
            $item['payment_method'],
            'Rp ' . number_format((float) $item['collected_amount'], 0, ',', '.'),
        ], $report['items']);

        return [
            'title' => 'Laporan Tagihan Tertagih (Lunas)',
            'period_label' => $periodLabel,
            'filename_prefix' => 'laporan-tertagih',
            'headings' => ['No. Tagihan', 'Periode', 'Kosan', 'No. Pintu', 'Penghuni', 'Tanggal Bayar', 'Metode', 'Nominal Tertagih'],
            'rows' => $rows,
        ];
    }

    /**
     * Calculate 6-month historical cash flow trend.
     *
     * @return array<int, array<string, mixed>>
     */
    private function calculateSixMonthTrend(int $endYear, int $endMonth, ?string $propertyId = null): array
    {
        $trend = [];
        $baseDate = Carbon::createFromDate($endYear, $endMonth, 1)->startOfMonth();

        for ($i = 5; $i >= 0; $i--) {
            $target = (clone $baseDate)->subMonths($i);
            $y = (int) $target->format('Y');
            $m = (int) $target->format('m');

            $incomeQuery = Payment::where('status', 'success');
            $this->applyEffectivePaymentDateFilter($incomeQuery, $y, $m);
            $invoicedQuery = Invoice::whereYear('created_at', $y)
                ->whereMonth('created_at', $m);

            if (!empty($propertyId)) {
                $incomeQuery->whereHas('invoice.tenancy.room', fn ($q) => $q->where('property_id', $propertyId));
                $invoicedQuery->whereHas('tenancy.room', fn ($q) => $q->where('property_id', $propertyId));
            }

            $trend[] = [
                'month' => $target->translatedFormat('M Y'),
                'short_month' => $target->translatedFormat('M'),
                'income' => (float) $incomeQuery->sum('amount'),
                'invoiced' => (float) $invoicedQuery->sum('total_amount'),
            ];
        }

        return $trend;
    }

    /**
     * Filter payment berdasarkan tanggal efektif (verified_at bila ada, fallback created_at).
     */
    private function applyEffectivePaymentDateFilter($query, int $year, int $month = 0): void
    {
        $query->where(function ($dq) use ($year, $month) {
            $dq->where(function ($a) use ($year, $month) {
                $a->whereNotNull('verified_at')->whereYear('verified_at', $year);
                if ($month > 0) {
                    $a->whereMonth('verified_at', $month);
                }
            })->orWhere(function ($b) use ($year, $month) {
                $b->whereNull('verified_at')->whereYear('created_at', $year);
                if ($month > 0) {
                    $b->whereMonth('created_at', $month);
                }
            });
        });
    }
}

function StrSlug(string $title): string
{
    return strtolower(trim((string) preg_replace('/[^A-Za-z0-9-]+/', '-', $title)));
}
