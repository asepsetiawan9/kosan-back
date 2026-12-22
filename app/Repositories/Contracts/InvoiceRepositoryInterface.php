<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\Invoice;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface InvoiceRepositoryInterface
{
    public function getPaginated(array $filters = [], int $perPage = 15): LengthAwarePaginator;
    public function getSummary(array $filters = []): array;
    public function findById(string $id): ?Invoice;
    public function create(array $data, array $items = []): Invoice;
    public function update(Invoice $invoice, array $data, array $items = []): Invoice;
    public function updateStatus(Invoice $invoice, string $status, ?string $verifiedBy = null): Invoice;
    public function delete(Invoice $invoice): bool;
    public function generateInvoiceNumber(string $period): string;
}
