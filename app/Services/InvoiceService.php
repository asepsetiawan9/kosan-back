<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Invoice;
use App\Repositories\Contracts\InvoiceRepositoryInterface;
use App\Repositories\Contracts\TenancyRepositoryInterface;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;

class InvoiceService
{
    public function __construct(
        private readonly InvoiceRepositoryInterface $invoiceRepository,
        private readonly TenancyRepositoryInterface $tenancyRepository
    ) {}

    public function getPaginatedInvoices(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        return $this->invoiceRepository->getPaginated($filters, $perPage);
    }

    public function getInvoiceSummary(array $filters = []): array
    {
        return $this->invoiceRepository->getSummary($filters);
    }

    public function getInvoiceById(string $id): Invoice
    {
        $invoice = $this->invoiceRepository->findById($id);
        if (!$invoice) {
            throw ValidationException::withMessages(['invoice' => ['Data tagihan tidak ditemukan.']]);
        }
        return $invoice;
    }

    public function createManualInvoice(array $data): Invoice
    {
        $tenancy = $this->tenancyRepository->findById($data['tenancy_id']);
        if (!$tenancy) {
            throw ValidationException::withMessages(['tenancy_id' => ['Data penyewa tidak valid.']]);
        }

        $items = $data['items'] ?? [];
        if (empty($items)) {
            throw ValidationException::withMessages(['items' => ['Tagihan wajib memiliki minimal 1 rincian item.']]);
        }

        $totalAmount = 0.0;
        foreach ($items as $item) {
            $totalAmount += (float) $item['amount'];
        }

        $period = $data['period'] ?? Carbon::parse($data['due_date'])->format('Y-m');
        $invoiceNumber = $this->invoiceRepository->generateInvoiceNumber($period);

        if (!empty($data['due_date'])) {
            $baseDue = Carbon::parse($data['due_date']);
        } else {
            $periodMonth = Carbon::createFromFormat('Y-m', $period)->startOfMonth();
            $dueDay = min(max((int) ($tenancy->billing_due_day ?: 1), 1), $periodMonth->daysInMonth);
            $baseDue = $periodMonth->copy()->setDay($dueDay);
        }

        $dueDate2 = !empty($data['due_date_2']) ? $data['due_date_2'] : $baseDue->copy()->addDays(3)->toDateString();
        $dueDate3 = !empty($data['due_date_3']) ? $data['due_date_3'] : Carbon::parse($dueDate2)->addDays(4)->toDateString();

        $invoiceData = [
            'tenancy_id' => $tenancy->id,
            'invoice_number' => $invoiceNumber,
            'period' => $period,
            'total_amount' => $totalAmount,
            'paid_amount' => 0,
            'status' => 'belum_bayar',
            'due_date' => $baseDue->toDateString(),
            'due_date_2' => $dueDate2,
            'due_date_3' => $dueDate3,
        ];

        return $this->invoiceRepository->create($invoiceData, $items);
    }

    public function updateInvoice(string $id, array $data): Invoice
    {
        $invoice = $this->getInvoiceById($id);

        if ($invoice->status === 'lunas') {
            throw ValidationException::withMessages([
                'invoice' => ['Tagihan yang sudah berstatus Lunas tidak dapat diedit.'],
            ]);
        }

        $items = $data['items'] ?? [];
        if (empty($items)) {
            throw ValidationException::withMessages(['items' => ['Tagihan wajib memiliki minimal 1 rincian item.']]);
        }

        $totalAmount = 0.0;
        foreach ($items as $item) {
            $totalAmount += (float) $item['amount'];
        }

        $dueDate1 = $data['due_date'] ?? $invoice->due_date?->format('Y-m-d');
        $baseDue = Carbon::parse($dueDate1);
        $dueDate2 = $data['due_date_2'] ?? $invoice->due_date_2?->format('Y-m-d') ?? $baseDue->copy()->addDays(3)->toDateString();
        $dueDate3 = $data['due_date_3'] ?? $invoice->due_date_3?->format('Y-m-d') ?? Carbon::parse($dueDate2)->addDays(4)->toDateString();

        $updateData = [
            'period' => $data['period'] ?? $invoice->period,
            'total_amount' => $totalAmount,
            'due_date' => $dueDate1,
            'due_date_2' => $dueDate2,
            'due_date_3' => $dueDate3,
        ];

        return $this->invoiceRepository->update($invoice, $updateData, $items);
    }

    public function updateStatus(string $id, string $status, ?string $verifiedBy = null): Invoice
    {
        $invoice = $this->getInvoiceById($id);

        $validStatuses = [
            'belum_bayar',
            'sebagian_dibayar',
            'menunggu_verifikasi',
            'lunas',
            'terlambat',
            'dibatalkan',
        ];

        if (!in_array($status, $validStatuses, true)) {
            throw ValidationException::withMessages(['status' => ['Status tagihan tidak valid.']]);
        }

        return $this->invoiceRepository->updateStatus($invoice, $status, $verifiedBy);
    }

    public function deleteInvoice(string $id): bool
    {
        $invoice = $this->getInvoiceById($id);

        if ($invoice->status === 'lunas' || (float) $invoice->paid_amount > 0) {
            throw ValidationException::withMessages([
                'invoice' => ['Tagihan yang sudah lunas atau memiliki riwayat pembayaran tidak dapat dihapus.'],
            ]);
        }

        return $this->invoiceRepository->delete($invoice);
    }
}
