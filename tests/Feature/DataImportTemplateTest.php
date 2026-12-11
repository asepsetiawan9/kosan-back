<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class DataImportTemplateTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'role' => 'admin',
            'is_active' => true,
        ]);
    }

    public function test_admin_can_download_uniform_excel_templates_for_all_entities(): void
    {
        foreach (['properties', 'owners', 'rooms', 'tenancies'] as $type) {
            $response = $this->actingAs($this->admin, 'sanctum')
                ->get("/api/admin/import/template?type={$type}");

            $response->assertStatus(200);
            $this->assertStringContainsString(
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                (string) $response->headers->get('content-type')
            );
        }
    }

    public function test_admin_can_import_properties_owners_rooms_and_tenancies_from_excel(): void
    {
        // 1. Import Property
        $propFile = $this->createExcelUpload('properties.xlsx', [
            ['nama_properti', 'alamat', 'kota', 'provinsi', 'kode_pos', 'nama_pemilik', 'telepon_pemilik', 'email_pemilik', 'google_maps_url', 'tiktok_url'],
            ['Kosan Test Import', 'Jl. Test No. 1', 'Bandung', 'Jawa Barat', '40111', 'Pak Test', '08111111111', '', '', ''],
        ]);

        $this->actingAs($this->admin, 'sanctum')
            ->post('/api/admin/import', ['type' => 'properties', 'file' => $propFile], ['Accept' => 'application/json'])
            ->assertStatus(200)
            ->assertJsonPath('data.created', 1);

        // 2. Import Owner
        $ownerFile = $this->createExcelUpload('owners.xlsx', [
            ['nama_pemilik', 'telepon', 'email', 'npwp', 'alamat_lengkap', 'nama_bank', 'nomor_rekening', 'atas_nama_rekening', 'catatan', 'status_aktif'],
            ['Pak Test', '08111111111', 'paktest@example.com', '12.345.678.9-012.000', 'Jl. Owner No. 2', 'BCA', '123456', 'Pak Test', '', 'aktif'],
        ]);

        $this->actingAs($this->admin, 'sanctum')
            ->post('/api/admin/import', ['type' => 'owners', 'file' => $ownerFile], ['Accept' => 'application/json'])
            ->assertStatus(200)
            ->assertJsonPath('data.created', 1);

        // 3. Import Room
        $roomFile = $this->createExcelUpload('rooms.xlsx', [
            ['nomor_kamar', 'nama_kamar', 'nama_properti', 'nama_pemilik', 'tipe', 'harga_bulanan', 'status', 'deskripsi'],
            ['IMP-01', 'Kamar Import 01', 'Kosan Test Import', 'Pak Test', 'deluxe', 1500000, 'kosong', 'AC + WiFi'],
        ]);

        $this->actingAs($this->admin, 'sanctum')
            ->post('/api/admin/import', ['type' => 'rooms', 'file' => $roomFile], ['Accept' => 'application/json'])
            ->assertStatus(200)
            ->assertJsonPath('data.created', 1);

        // 4. Import Tenancy
        $tenancyFile = $this->createExcelUpload('tenancies.xlsx', [
            ['nomor_kamar', 'nama_penyewa', 'telepon', 'email', 'nik', 'tgl_lahir', 'alamat', 'pekerjaan', 'tempat_bekerja', 'tgl_mulai_sewa', 'tgl_jatuh_tempo', 'deposit', 'buat_tagihan_pertama'],
            ['IMP-01', 'Siti Import', '081233344455', '', '3273010101980002', '1998-05-10', 'Jl. Penyewa No. 9', 'Desainer', 'Studio Kreatif', '2026-12-01', 5, 0, 'ya'],
        ]);

        $this->actingAs($this->admin, 'sanctum')
            ->post('/api/admin/import', ['type' => 'tenancies', 'file' => $tenancyFile], ['Accept' => 'application/json'])
            ->assertStatus(200)
            ->assertJsonPath('data.created', 1);

        $this->assertDatabaseHas('properties', ['name' => 'Kosan Test Import']);
        $this->assertDatabaseHas('owners', ['name' => 'Pak Test', 'npwp' => '12.345.678.9-012.000']);
        $this->assertDatabaseHas('rooms', ['room_number' => 'IMP-01', 'status' => 'terisi']);
        $this->assertDatabaseHas('tenancies', ['tenant_name' => 'Siti Import', 'tenant_nik' => '3273010101980002']);
    }

    /**
     * @param array<int, array<int, string|int>> $rows
     */
    private function createExcelUpload(string $filename, array $rows): UploadedFile
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        foreach ($rows as $rowIndex => $row) {
            foreach ($row as $colIndex => $val) {
                $colLetter = chr(65 + $colIndex);
                $sheet->setCellValue("{$colLetter}" . ($rowIndex + 1), $val);
            }
        }

        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('test_', true) . '_' . $filename;
        $writer = new Xlsx($spreadsheet);
        $writer->save($path);

        return new UploadedFile(
            $path,
            $filename,
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true
        );
    }
}
