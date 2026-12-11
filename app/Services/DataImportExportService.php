<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Owner;
use App\Models\Property;
use App\Models\Room;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class DataImportExportService
{
    public function __construct(
        private readonly TenancyService $tenancyService
    ) {}

    /**
     * @return array<string, array{filename: string, headers: array<int, string>, sample: array<int, string|int>}>
     */
    public function getTemplateDefinitions(): array
    {
        return [
            'properties' => [
                'filename' => 'template-import-properti.xlsx',
                'headers' => [
                    'nama_properti',
                    'alamat',
                    'kota',
                    'provinsi',
                    'kode_pos',
                    'nama_pemilik',
                    'telepon_pemilik',
                    'email_pemilik',
                    'google_maps_url',
                    'tiktok_url',
                ],
                'sample' => [
                    'Kosan Melati Indah',
                    'Jl. Melati No. 12, Sukajadi',
                    'Bandung',
                    'Jawa Barat',
                    '40162',
                    'H. Ahmad Subarjo',
                    '081234567890',
                    'ahmad@example.com',
                    'https://maps.google.com/?q=-6.8915,107.6107',
                    'https://www.tiktok.com/@kosanmelati',
                ],
            ],
            'owners' => [
                'filename' => 'template-import-pemilik.xlsx',
                'headers' => [
                    'nama_pemilik',
                    'telepon',
                    'email',
                    'npwp',
                    'alamat_lengkap',
                    'nama_bank',
                    'nomor_rekening',
                    'atas_nama_rekening',
                    'catatan',
                    'status_aktif',
                ],
                'sample' => [
                    'H. Ahmad Subarjo',
                    '081234567890',
                    'ahmad@example.com',
                    '12.345.678.9-012.000',
                    'Jl. Merdeka No. 10, Bandung',
                    'BCA',
                    '1234567890',
                    'Ahmad Subarjo',
                    'Pemilik blok A',
                    'aktif',
                ],
            ],
            'rooms' => [
                'filename' => 'template-import-kamar.xlsx',
                'headers' => [
                    'nomor_kamar',
                    'nama_kamar',
                    'nama_properti',
                    'nama_pemilik',
                    'tipe',
                    'harga_bulanan',
                    'status',
                    'deskripsi',
                ],
                'sample' => [
                    'A-101',
                    'Kamar A-101 AC',
                    'Kosan Melati Indah',
                    'H. Ahmad Subarjo',
                    'deluxe',
                    1500000,
                    'kosong',
                    'Kamar AC, kamar mandi dalam, WiFi',
                ],
            ],
            'tenancies' => [
                'filename' => 'template-import-penyewa.xlsx',
                'headers' => [
                    'nomor_kamar',
                    'nama_penyewa',
                    'telepon',
                    'email',
                    'nik',
                    'tgl_lahir',
                    'alamat',
                    'pekerjaan',
                    'tempat_bekerja',
                    'tgl_mulai_sewa',
                    'tgl_jatuh_tempo',
                    'deposit',
                    'buat_tagihan_pertama',
                ],
                'sample' => [
                    'A-101',
                    'Budi Santoso',
                    '081298765432',
                    'budi@example.com',
                    '3273010101990001',
                    '1999-01-15',
                    'Jl. Kebon Jeruk No. 5, Jakarta Barat',
                    'Karyawan Swasta',
                    'PT Teknologi Nusantara',
                    '2026-12-01',
                    5,
                    0,
                    'ya',
                ],
            ],
        ];
    }

    public function generateTemplateFile(string $type): array
    {
        $definitions = $this->getTemplateDefinitions();
        if (!isset($definitions[$type])) {
            throw ValidationException::withMessages(['type' => ['Tipe template tidak valid.']]);
        }

        $def = $definitions[$type];
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle(ucfirst($type));

        foreach ($def['headers'] as $index => $header) {
            $col = $this->columnLetter($index + 1);
            $sheet->setCellValue("{$col}1", $header);
            $sheet->setCellValue("{$col}2", $def['sample'][$index] ?? '');
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        $lastCol = $this->columnLetter(count($def['headers']));
        $sheet->getStyle("A1:{$lastCol}1")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => '0F766E'],
            ],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(24);

        $tempPath = tempnam(sys_get_temp_dir(), 'tpl_') . '.xlsx';
        $writer = new Xlsx($spreadsheet);
        $writer->save($tempPath);

        return [
            'path' => $tempPath,
            'filename' => $def['filename'],
        ];
    }

    /**
     * @return array{created: int, updated: int, skipped: int, errors: array<int, string>}
     */
    public function import(string $type, UploadedFile $file): array
    {
        $definitions = $this->getTemplateDefinitions();
        if (!isset($definitions[$type])) {
            throw ValidationException::withMessages(['type' => ['Tipe import tidak valid.']]);
        }

        $spreadsheet = IOFactory::load($file->getRealPath());
        $rows = $spreadsheet->getActiveSheet()->toArray(null, true, true, false);

        if (count($rows) < 2) {
            throw ValidationException::withMessages([
                'file' => ['File tidak memiliki baris data. Gunakan template yang disediakan.'],
            ]);
        }

        $rawHeaders = array_map(
            fn ($h) => strtolower(trim((string) $h)),
            $rows[0] ?? []
        );

        $created = 0;
        $updated = 0;
        $skipped = 0;
        $errors = [];

        foreach (array_slice($rows, 1) as $offset => $row) {
            $rowNumber = $offset + 2;
            if ($this->isRowEmpty($row)) {
                continue;
            }

            $assoc = [];
            foreach ($rawHeaders as $colIndex => $header) {
                if ($header !== '') {
                    $assoc[$header] = isset($row[$colIndex]) ? trim((string) $row[$colIndex]) : '';
                }
            }

            try {
                $result = match ($type) {
                    'properties' => $this->importPropertyRow($assoc),
                    'owners' => $this->importOwnerRow($assoc),
                    'rooms' => $this->importRoomRow($assoc),
                    'tenancies' => $this->importTenancyRow($assoc),
                };

                if ($result === 'created') {
                    $created++;
                } elseif ($result === 'updated') {
                    $updated++;
                } else {
                    $skipped++;
                }
            } catch (\Throwable $e) {
                $skipped++;
                $errors[] = "Baris {$rowNumber}: {$e->getMessage()}";
            }
        }

        return [
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
            'errors' => $errors,
        ];
    }

    private function importPropertyRow(array $row): string
    {
        $validator = Validator::make($row, [
            'nama_properti' => ['required', 'string', 'max:255'],
            'alamat' => ['required', 'string'],
            'nama_pemilik' => ['required', 'string', 'max:255'],
        ]);

        if ($validator->fails()) {
            throw new \RuntimeException($validator->errors()->first());
        }

        $existing = Property::where('name', $row['nama_properti'])->first();
        $payload = [
            'name' => $row['nama_properti'],
            'address' => $row['alamat'],
            'city' => $row['kota'] ?: null,
            'province' => $row['provinsi'] ?: null,
            'postal_code' => $row['kode_pos'] ?: null,
            'owner_name' => $row['nama_pemilik'],
            'owner_phone' => $row['telepon_pemilik'] ?: null,
            'owner_email' => $row['email_pemilik'] ?: null,
            'google_maps_url' => $row['google_maps_url'] ?: null,
            'tiktok_url' => $row['tiktok_url'] ?: null,
        ];

        if ($existing) {
            $existing->update($payload);
            return 'updated';
        }

        Property::create($payload);
        return 'created';
    }

    private function importOwnerRow(array $row): string
    {
        $validator = Validator::make($row, [
            'nama_pemilik' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
        ]);

        if ($validator->fails()) {
            throw new \RuntimeException($validator->errors()->first());
        }

        $isActive = !in_array(strtolower($row['status_aktif'] ?? 'aktif'), ['nonaktif', 'tidak', '0', 'false'], true);
        $existing = Owner::where('name', $row['nama_pemilik'])->first();

        $payload = [
            'name' => $row['nama_pemilik'],
            'phone' => $row['telepon'] ?: null,
            'email' => $row['email'] ?: null,
            'npwp' => $row['npwp'] ?: null,
            'address' => $row['alamat_lengkap'] ?: null,
            'bank_name' => $row['nama_bank'] ?: null,
            'bank_account_number' => $row['nomor_rekening'] ?: null,
            'bank_account_holder' => $row['atas_nama_rekening'] ?: null,
            'notes' => $row['catatan'] ?: null,
            'is_active' => $isActive,
        ];

        if ($existing) {
            $existing->update($payload);
            return 'updated';
        }

        Owner::create($payload);
        return 'created';
    }

    private function importRoomRow(array $row): string
    {
        $type = strtolower($row['tipe'] ?? 'standar');
        $status = strtolower($row['status'] ?? 'kosong');

        $validator = Validator::make([
            'nomor_kamar' => $row['nomor_kamar'] ?? '',
            'nama_kamar' => $row['nama_kamar'] ?? '',
            'tipe' => $type,
            'harga_bulanan' => $row['harga_bulanan'] ?? '',
            'status' => $status,
        ], [
            'nomor_kamar' => ['required', 'string', 'max:50'],
            'nama_kamar' => ['required', 'string', 'max:255'],
            'tipe' => ['required', 'in:standar,deluxe,vip,paviliun'],
            'harga_bulanan' => ['required', 'numeric', 'min:0'],
            'status' => ['required', 'in:kosong,terisi,maintenance'],
        ]);

        if ($validator->fails()) {
            throw new \RuntimeException($validator->errors()->first());
        }

        $propertyId = !empty($row['nama_properti'])
            ? Property::where('name', $row['nama_properti'])->value('id')
            : null;
        $ownerId = !empty($row['nama_pemilik'])
            ? Owner::where('name', $row['nama_pemilik'])->value('id')
            : null;

        $existing = Room::where('room_number', $row['nomor_kamar'])->first();
        $payload = [
            'room_number' => $row['nomor_kamar'],
            'name' => $row['nama_kamar'],
            'property_id' => $propertyId,
            'owner_id' => $ownerId,
            'type' => $type,
            'base_price' => (float) $row['harga_bulanan'],
            'status' => $status,
            'description' => $row['deskripsi'] ?: null,
        ];

        if ($existing) {
            $existing->update($payload);
            return 'updated';
        }

        Room::create($payload);
        return 'created';
    }

    private function importTenancyRow(array $row): string
    {
        $validator = Validator::make($row, [
            'nomor_kamar' => ['required', 'string'],
            'nama_penyewa' => ['required', 'string', 'max:255'],
            'telepon' => ['required', 'string', 'max:20'],
            'tgl_mulai_sewa' => ['required', 'string'],
        ]);

        if ($validator->fails()) {
            throw new \RuntimeException($validator->errors()->first());
        }

        $room = Room::where('room_number', $row['nomor_kamar'])->first();
        if (!$room) {
            throw new \RuntimeException("Kamar '{$row['nomor_kamar']}' tidak ditemukan.");
        }

        $startDate = Carbon::parse($row['tgl_mulai_sewa'])->format('Y-m-d');
        $birthDate = !empty($row['tgl_lahir']) ? Carbon::parse($row['tgl_lahir'])->format('Y-m-d') : null;
        $dueDay = !empty($row['tgl_jatuh_tempo']) ? max(1, min(31, (int) $row['tgl_jatuh_tempo'])) : 1;
        $deposit = !empty($row['deposit']) ? (float) $row['deposit'] : 0.0;
        $createFirstInvoice = !in_array(strtolower($row['buat_tagihan_pertama'] ?? 'ya'), ['tidak', 'no', '0', 'false'], true);

        $this->tenancyService->createTenancy([
            'room_id' => $room->id,
            'tenant_name' => $row['nama_penyewa'],
            'tenant_phone' => $row['telepon'],
            'tenant_email' => $row['email'] ?: null,
            'tenant_nik' => $row['nik'] ?: null,
            'tenant_birth_date' => $birthDate,
            'tenant_address' => $row['alamat'] ?: null,
            'tenant_occupation' => $row['pekerjaan'] ?: null,
            'tenant_workplace' => $row['tempat_bekerja'] ?: null,
            'start_date' => $startDate,
            'billing_due_day' => $dueDay,
            'deposit_amount' => $deposit,
        ], $createFirstInvoice);

        return 'created';
    }

    private function isRowEmpty(array $row): bool
    {
        foreach ($row as $cell) {
            if (trim((string) $cell) !== '') {
                return false;
            }
        }
        return true;
    }

    private function columnLetter(int $index): string
    {
        $letter = '';
        while ($index > 0) {
            $mod = ($index - 1) % 26;
            $letter = chr(65 + $mod) . $letter;
            $index = (int) (($index - $mod) / 26);
        }
        return $letter;
    }
}
