<!DOCTYPE html>
<html lang="{{ $locale === 'hi_IN' ? 'hi' : 'en' }}">
<head>
    <meta charset="UTF-8">
    <style>
        body { font-family: {{ $locale === 'hi_IN' ? 'freesans' : "'DejaVu Sans'" }}, sans-serif; font-size: 10.5px; color: #111827; padding: 18px; }
        h1 { font-size: 16px; margin: 0 0 4px 0; color: #1e3a8a; }
        .sub { color: #4b5563; margin-bottom: 10px; }
        .summary { margin-bottom: 10px; padding: 8px 10px; background: #f8fafc; border: 1px solid #d1d5db; }
        table { width: 100%; border-collapse: collapse; margin-top: 8px; }
        th, td { border: 1px solid #d1d5db; padding: 5px 6px; text-align: left; }
        th { background: #f3f4f6; font-weight: bold; }
        tfoot td { background: #f8fafc; font-weight: bold; border-top: 1.5px solid #475569; }
        .num { text-align: right; white-space: nowrap; }
    </style>
</head>
<body>
    <h1>{{ $company->name }}</h1>
    <div class="sub">
        Ledger Statement: <strong>{{ $ledger->name }}</strong>
        @if(! empty($ledger->gstin))
            &nbsp;|&nbsp; GSTIN: {{ $ledger->gstin }}
        @endif
        @if(! empty($statement['period_from']) && ! empty($statement['period_to']))
            &nbsp;({{ $statement['period_from'] }} to {{ $statement['period_to'] }})
        @endif
    </div>

    <div class="summary">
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
                <th class="num">Running Balance</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td>{{ $statement['period_from'] ?? '' }}</td>
                <td>Opening</td>
                <td>—</td>
                <td><strong>Opening Balance</strong></td>
                <td class="num"></td>
                <td class="num"></td>
                <td class="num"><strong>{{ $statement['opening_balance_display'] ?? $ledger->opening_balance }}</strong></td>
            </tr>
            @foreach(($statement['entries'] ?? []) as $entry)
                <tr>
                    <td>{{ $entry['voucher_date'] ?? '' }}</td>
                    <td>{{ $entry['voucher_type'] ?? '' }}</td>
                    <td>{{ $entry['voucher_number'] ?? '' }}</td>
                    <td>{{ $entry['narration'] ?? ($entry['particulars'] ?? '') }}</td>
                    <td class="num">{{ $entry['debit'] ?? '' }}</td>
                    <td class="num">{{ $entry['credit'] ?? '' }}</td>
                    <td class="num">{{ $entry['running_balance'] ?? '' }}</td>
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr>
                <td colspan="4" class="num">Period Totals &amp; Closing Balance</td>
                <td class="num">{{ $statement['total_debit_display'] ?? '' }}</td>
                <td class="num">{{ $statement['total_credit_display'] ?? '' }}</td>
                <td class="num">{{ $statement['closing_balance_display'] ?? $ledger->closing_balance }}</td>
            </tr>
        </tfoot>
    </table>
</body>
</html>
