<?php

declare(strict_types=1);

namespace App\Exports;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class TabularReportExport implements FromCollection, WithHeadings, ShouldAutoSize, WithStyles
{
    /**
     * @param Collection<int, array<int|string, mixed>> $rows
     * @param array<int, string> $headings
     */
    public function __construct(
        private readonly Collection $rows,
        private readonly array $headings
    ) {}

    public function collection(): Collection
    {
        return $this->rows;
    }

    public function headings(): array
    {
        return $this->headings;
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => ['font' => ['bold' => true, 'color' => ['rgb' => '0F766E']]],
        ];
    }
}
