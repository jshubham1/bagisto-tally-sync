<!DOCTYPE html>
<html lang="{{ $locale === 'hi_IN' ? 'hi' : 'en' }}">
<head>
    <meta charset="UTF-8">
    <style>
        body { font-family: {{ $locale === 'hi_IN' ? 'freesans' : "'DejaVu Sans'" }}, sans-serif; font-size: 11px; color: #111827; padding: 18px; }
        h1 { font-size: 16px; margin: 0 0 4px 0; }
        .sub { color: #4b5563; margin-bottom: 12px; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        th, td { border: 1px solid #d1d5db; padding: 6px; text-align: left; }
        th { background: #f3f4f6; }
        .num { text-align: right; }
    </style>
</head>
<body>
    <h1>{{ $company->name }}</h1>
    <div class="sub">
        Ledger Statement: <strong>{{ $ledger->name }}</strong>
        @if(!empty($statement['period_from']) && !empty($statement['period_to']))
            ({{ $statement['period_from'] }} to {{ $statement['period_to'] }})
        @endif
    </div>

    <div>
        <strong>Opening Balance:</strong> {{ $statement['opening_balance_display'] ?? $ledger->opening_balance }}
        &nbsp;|&nbsp;
        <strong>Closing Balance:</strong> {{ $statement['closing_balance_display'] ?? $ledger->closing_balance }}
    </div>

    <table>
        <thead>
            <tr>
                <th>Date</th>
                <th>Voucher Type</th>
                <th>Voucher No</th>
                <th>Particulars</th>
                <th class="num">Debit</th>
                <th class="num">Credit</th>
            </tr>
        </thead>
        <tbody>
            @foreach(($statement['entries'] ?? []) as $entry)
                <tr>
                    <td>{{ $entry['voucher_date'] ?? '' }}</td>
                    <td>{{ $entry['voucher_type'] ?? '' }}</td>
                    <td>{{ $entry['voucher_number'] ?? '' }}</td>
                    <td>{{ $entry['narration'] ?? ($entry['particulars'] ?? '') }}</td>
                    <td class="num">{{ $entry['debit'] ?? '' }}</td>
                    <td class="num">{{ $entry['credit'] ?? '' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</body>
</html>
