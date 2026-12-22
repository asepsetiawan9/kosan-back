<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Laporan Kosan & Unit Pintu</title>
    <style>
        @page { margin: 16mm 12mm; }
        body { font-family: 'Helvetica Neue', Helvetica, Arial, sans-serif; font-size: 9pt; color: #1e293b; line-height: 1.35; }
        .header { border-bottom: 2px solid #0f766e; padding-bottom: 8px; margin-bottom: 14px; }
        .header h1 { font-size: 14pt; color: #0f766e; margin: 0 0 3px 0; text-transform: uppercase; }
        .subtitle { font-size: 8.5pt; color: #64748b; }
        .metrics { width: 100%; border-collapse: collapse; margin-bottom: 14px; }
        .card { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 6px; padding: 8px 10px; text-align: center; }
        .card-title { font-size: 7.5pt; color: #64748b; text-transform: uppercase; margin-bottom: 2px; }
        .card-value { font-size: 11pt; font-weight: bold; color: #0f766e; }
        .prop-box { border: 1px solid #cbd5e1; border-radius: 6px; margin-bottom: 14px; page-break-inside: avoid; }
        .prop-head { background: #f1f5f9; padding: 8px 10px; border-bottom: 1px solid #cbd5e1; }
        .prop-title { font-size: 10.5pt; font-weight: bold; color: #0f172a; margin: 0; }
        .prop-meta { font-size: 8pt; color: #475569; margin-top: 2px; }
        table.rooms { width: 100%; border-collapse: collapse; }
        table.rooms th { background: #ffffff; color: #475569; font-size: 7.5pt; text-transform: uppercase; padding: 5px 8px; border-bottom: 1px solid #cbd5e1; text-align: left; }
        table.rooms td { padding: 5px 8px; font-size: 8pt; border-bottom: 1px solid #f1f5f9; }
        .text-right { text-align: right !important; }
        .emerald { color: #047857; font-weight: bold; }
        .rose { color: #be123c; font-weight: bold; }
        .footer { margin-top: 18px; font-size: 7.5pt; color: #94a3b8; text-align: center; border-top: 1px solid #e2e8f0; padding-top: 6px; }
    </style>
</head>
<body>
    <div class="header">
        <h1>Laporan Kosan, Okupansi Pintu &amp; Penagihan</h1>
        <div class="subtitle">Periode: <strong>{{ $report['period_label'] }}</strong> | Tanggal Cetak: {{ $printed_at }}</div>
    </div>

    <table class="metrics">
        <tr>
            <td style="width: 24%; padding-right: 6px;">
                <div class="card">
                    <div class="card-title">Okupansi Pintu</div>
                    <div class="card-value">{{ $report['summary']['occupied_rooms'] }}/{{ $report['summary']['total_rooms'] }} ({{ $report['summary']['occupancy_rate'] }}%)</div>
                </div>
            </td>
            <td style="width: 25%; padding: 0 3px;">
                <div class="card">
                    <div class="card-title">Total Ditagihkan</div>
                    <div class="card-value" style="color: #0f172a;">Rp {{ number_format($report['summary']['total_invoiced'], 0, ',', '.') }}</div>
                </div>
            </td>
            <td style="width: 25%; padding: 0 3px;">
                <div class="card">
                    <div class="card-title">Total Tertagih</div>
                    <div class="card-value">Rp {{ number_format($report['summary']['total_collected'], 0, ',', '.') }}</div>
                </div>
            </td>
            <td style="width: 26%; padding-left: 6px;">
                <div class="card">
                    <div class="card-title">Belum Tertagih</div>
                    <div class="card-value" style="color: #be123c;">Rp {{ number_format($report['summary']['total_uncollected'], 0, ',', '.') }}</div>
                </div>
            </td>
        </tr>
    </table>

    @forelse($report['properties'] as $prop)
    <div class="prop-box">
        <div class="prop-head">
            <div class="prop-title">{{ $prop['property_name'] }} ({{ $prop['occupied_rooms'] }}/{{ $prop['total_rooms'] }} Terisi • {{ $prop['occupancy_rate'] }}%)</div>
            <div class="prop-meta">
                {{ $prop['city'] ? $prop['city'] . ' • ' : '' }}Ditagihkan: Rp {{ number_format($prop['total_invoiced'], 0, ',', '.') }} |
                Tertagih: Rp {{ number_format($prop['total_collected'], 0, ',', '.') }} |
                Piutang: Rp {{ number_format($prop['total_uncollected'], 0, ',', '.') }}
            </div>
        </div>
        <table class="rooms">
            <thead>
                <tr>
                    <th>No. Pintu</th>
                    <th>Status</th>
                    <th>Penghuni Aktif</th>
                    <th>Pemilik</th>
                    <th class="text-right">Ditagihkan</th>
                    <th class="text-right">Tertagih</th>
                    <th class="text-right">Belum Tertagih</th>
                </tr>
            </thead>
            <tbody>
                @forelse($prop['rooms'] as $r)
                <tr>
                    <td><strong>{{ $r['room_number'] }}</strong> — {{ $r['room_name'] }}</td>
                    <td style="text-transform: capitalize;">{{ $r['status'] }}</td>
                    <td>{{ $r['tenant_name'] ?? 'Kosong' }}</td>
                    <td>{{ $r['owner_name'] ?? '-' }}</td>
                    <td class="text-right">Rp {{ number_format($r['invoiced'], 0, ',', '.') }}</td>
                    <td class="text-right emerald">Rp {{ number_format($r['collected'], 0, ',', '.') }}</td>
                    <td class="text-right rose">Rp {{ number_format($r['uncollected'], 0, ',', '.') }}</td>
                </tr>
                @empty
                <tr>
                    <td colspan="7" style="text-align: center; color: #94a3b8;">Belum ada unit pintu terdaftar.</td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @empty
    <p style="text-align: center; color: #94a3b8;">Tidak ada data kosan yang sesuai dengan filter.</p>
    @endforelse

    <div class="footer">Dicetak otomatis dari Sistem Manajemen Kos &amp; Kontrakan Pro.</div>
</body>
</html>
