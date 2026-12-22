<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>{{ $title }}</title>
    <style>
        @page { margin: 16mm 12mm; }
        body { font-family: 'Helvetica Neue', Helvetica, Arial, sans-serif; font-size: 9pt; color: #1e293b; line-height: 1.35; }
        .header { border-bottom: 2px solid #0f766e; padding-bottom: 8px; margin-bottom: 14px; }
        .header h1 { font-size: 14pt; color: #0f766e; margin: 0 0 3px 0; text-transform: uppercase; }
        .subtitle { font-size: 8.5pt; color: #64748b; }
        table { width: 100%; border-collapse: collapse; margin-top: 8px; }
        th { background: #f1f5f9; color: #334155; font-size: 8pt; text-align: left; padding: 6px 8px; border-bottom: 1px solid #cbd5e1; }
        td { padding: 5px 8px; font-size: 8pt; border-bottom: 1px solid #f1f5f9; }
        .footer { margin-top: 18px; font-size: 7.5pt; color: #94a3b8; text-align: center; border-top: 1px solid #e2e8f0; padding-top: 6px; }
    </style>
</head>
<body>
    <div class="header">
        <h1>{{ $title }}</h1>
        <div class="subtitle">Periode: <strong>{{ $period_label }}</strong> | Tanggal Cetak: {{ $printed_at }}</div>
    </div>

    <table>
        <thead>
            <tr>
                @foreach($headings as $heading)
                <th>{{ $heading }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse($rows as $row)
            <tr>
                @foreach($row as $cell)
                <td>{{ $cell }}</td>
                @endforeach
            </tr>
            @empty
            <tr>
                <td colspan="{{ count($headings) }}" style="text-align: center; color: #94a3b8; padding: 14px;">Tidak ada data pada periode ini.</td>
            </tr>
            @endforelse
        </tbody>
    </table>

    <div class="footer">Dicetak otomatis dari Sistem Manajemen Kos &amp; Kontrakan Pro.</div>
</body>
</html>
