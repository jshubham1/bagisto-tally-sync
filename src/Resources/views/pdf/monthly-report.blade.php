<!DOCTYPE html>
<html lang="{{ $locale === 'hi_IN' ? 'hi' : 'en' }}">
<head>
    <meta charset="UTF-8">
    <style>
        body { font-family: {{ $locale === 'hi_IN' ? 'freesans' : "'DejaVu Sans'" }}, sans-serif; font-size: 11px; color: #111827; padding: 20px; }
        h1 { font-size: 18px; margin: 0 0 4px 0; color: #1e3a8a; }
        h2 { font-size: 13px; margin: 16px 0 6px 0; border-bottom: 1px solid #d1d5db; padding-bottom: 4px; color: #1e3a8a; }
        table { width: 100%; border-collapse: collapse; margin-top: 6px; }
        th, td { border: 1px solid #e5e7eb; padding: 6px 8px; text-align: left; }
        th { background: #f3f4f6; }
        .num { text-align: right; white-space: nowrap; }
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
            @foreach(['sales' => 'Sales', 'purchase' => 'Purchases', 'receipts' => 'Receipts', 'payments' => 'Payments', 'receivables' => 'Receivables', 'payables' => 'Payables', 'cash_bank' => 'Cash & Bank', 'expenses' => 'Total Expenses'] as $key => $label)
                <tr>
                    <td>{{ $label }}</td>
                    <td class="num">{{ $report['kpis'][$key]['count'] ?? '—' }}</td>
                    <td class="num">{{ $report['kpis'][$key]['formatted'] ?? '₹0.00' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    @if(! empty($report['top_customers']))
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

    @if(! empty($report['top_items']))
        <h2>Top Selling Items</h2>
        <table>
            <thead>
                <tr>
                    <th>Stock Item</th>
                    <th class="num">Qty</th>
                    <th class="num">Sales Value</th>
                </tr>
            </thead>
            <tbody>
                @foreach($report['top_items'] as $item)
                    <tr>
                        <td>{{ $item['stock_item_name'] }}</td>
                        <td class="num">{{ rtrim(rtrim((string) ($item['total_qty'] ?? '0'), '0'), '.') }}</td>
                        <td class="num">₹{{ $item['total_amount_decimal'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if(! empty($report['gst']['gstr3b']))
        <h2>GST Liability Summary (Books GSTR-3B)</h2>
        <table>
            <thead>
                <tr>
                    <th>Tax Head</th>
                    <th class="num">Output Tax (GSTR-1)</th>
                    <th class="num">Input ITC (GSTR-2)</th>
                    <th class="num">Net Payable</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td>CGST</td>
                    <td class="num">{{ \OpenTally\BagistoTallySync\Support\PaiseFormatter::formatInr((int) ($report['gst']['gstr3b']['output_cgst_paise'] ?? 0)) }}</td>
                    <td class="num">{{ \OpenTally\BagistoTallySync\Support\PaiseFormatter::formatInr((int) ($report['gst']['gstr3b']['input_cgst_paise'] ?? 0)) }}</td>
                    <td class="num">{{ \OpenTally\BagistoTallySync\Support\PaiseFormatter::formatInr((int) ($report['gst']['gstr3b']['net_cgst_payable_paise'] ?? 0)) }}</td>
                </tr>
                <tr>
                    <td>SGST</td>
                    <td class="num">{{ \OpenTally\BagistoTallySync\Support\PaiseFormatter::formatInr((int) ($report['gst']['gstr3b']['output_sgst_paise'] ?? 0)) }}</td>
                    <td class="num">{{ \OpenTally\BagistoTallySync\Support\PaiseFormatter::formatInr((int) ($report['gst']['gstr3b']['input_sgst_paise'] ?? 0)) }}</td>
                    <td class="num">{{ \OpenTally\BagistoTallySync\Support\PaiseFormatter::formatInr((int) ($report['gst']['gstr3b']['net_sgst_payable_paise'] ?? 0)) }}</td>
                </tr>
                <tr>
                    <td>IGST</td>
                    <td class="num">{{ \OpenTally\BagistoTallySync\Support\PaiseFormatter::formatInr((int) ($report['gst']['gstr3b']['output_igst_paise'] ?? 0)) }}</td>
                    <td class="num">{{ \OpenTally\BagistoTallySync\Support\PaiseFormatter::formatInr((int) ($report['gst']['gstr3b']['input_igst_paise'] ?? 0)) }}</td>
                    <td class="num">{{ \OpenTally\BagistoTallySync\Support\PaiseFormatter::formatInr((int) ($report['gst']['gstr3b']['net_igst_payable_paise'] ?? 0)) }}</td>
                </tr>
                <tr>
                    <td><strong>Net Total GST Payable</strong></td>
                    <td class="num"></td>
                    <td class="num"></td>
                    <td class="num"><strong>{{ \OpenTally\BagistoTallySync\Support\PaiseFormatter::formatInr((int) ($report['gst']['gstr3b']['net_total_payable_paise'] ?? 0)) }}</strong></td>
                </tr>
            </tbody>
        </table>
    @endif

    @if(! empty($report['ageing']['parties']))
        <h2>Receivables Ageing Overview</h2>
        <table>
            <thead>
                <tr>
                    <th>Party</th>
                    <th class="num">Closing Balance</th>
                    <th class="num">Bills Pending</th>
                    <th class="num">On Account</th>
                </tr>
            </thead>
            <tbody>
                @foreach(array_slice($report['ageing']['parties'], 0, 10) as $party)
                    <tr>
                        <td>{{ $party['party_name'] }}</td>
                        <td class="num">{{ \OpenTally\BagistoTallySync\Support\SignPresenter::presentFromPaise((int) ($party['closing_balance_paise'] ?? 0)) }}</td>
                        <td class="num">{{ \OpenTally\BagistoTallySync\Support\SignPresenter::presentFromPaise((int) ($party['bills_pending_paise'] ?? 0)) }}</td>
                        <td class="num">{{ \OpenTally\BagistoTallySync\Support\SignPresenter::presentFromPaise((int) ($party['on_account_paise'] ?? 0)) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</body>
</html>
