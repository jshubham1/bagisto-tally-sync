<!DOCTYPE html>
<html lang="{{ $locale === 'hi_IN' ? 'hi' : 'en' }}">
<head>
    <meta charset="UTF-8">
    <style>
        body { font-family: {{ $locale === 'hi_IN' ? 'freesans' : "'DejaVu Sans'" }}, sans-serif; font-size: 11px; color: #111827; padding: 20px; }
        h1 { font-size: 18px; margin: 0 0 4px 0; color: #1e3a8a; }
        h2 { font-size: 13px; margin: 16px 0 6px 0; border-bottom: 1px solid #d1d5db; padding-bottom: 4px; }
        table { width: 100%; border-collapse: collapse; margin-top: 6px; }
        th, td { border: 1px solid #e5e7eb; padding: 6px 8px; text-align: left; }
        th { background: #f3f4f6; }
        .num { text-align: right; }
    </style>
</head>
<body>
    <h1>{{ $company->name }} — Monthly Business Report</h1>
    <div>Period: <strong>{{ $report['month_label'] ?? '' }}</strong> ({{ $report['period_from'] ?? '' }} to {{ $report['period_to'] ?? '' }})</div>

    <h2>Key Performance Indicators</h2>
    <table>
        <thead>
            <tr>
                <th>Metric</th>
                <th class="num">Count</th>
                <th class="num">Amount</th>
            </tr>
        </thead>
        <tbody>
            @foreach(['sales' => 'Sales', 'purchase' => 'Purchases', 'receipts' => 'Receipts', 'payments' => 'Payments', 'receivables' => 'Receivables', 'payables' => 'Payables', 'cash_bank' => 'Cash & Bank'] as $key => $label)
                <tr>
                    <td>{{ $label }}</td>
                    <td class="num">{{ $report['kpis'][$key]['count'] ?? 0 }}</td>
                    <td class="num">{{ $report['kpis'][$key]['formatted'] ?? '₹0.00' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    @if(!empty($report['top_customers']))
        <h2>Top Customers</h2>
        <table>
            <thead>
                <tr>
                    <th>Customer</th>
                    <th class="num">Invoices</th>
                    <th class="num">Sales Value</th>
                </tr>
            </thead>
            <tbody>
                @foreach($report['top_customers'] as $customer)
                    <tr>
                        <td>{{ $customer['party_name'] }}</td>
                        <td class="num">{{ $customer['voucher_count'] }}</td>
                        <td class="num">₹{{ $customer['total_amount_decimal'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</body>
</html>
