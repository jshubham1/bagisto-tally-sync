<!DOCTYPE html>
<html lang="{{ $locale === 'hi_IN' ? 'hi' : 'en' }}">
<head>
    <meta charset="UTF-8">
    <style>
        body { font-family: {{ $locale === 'hi_IN' ? 'freesans' : "'DejaVu Sans'" }}, sans-serif; font-size: 11px; color: #111827; padding: 18px; }
        h2 { margin: 0 0 6px 0; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        th, td { border-bottom: 1px solid #d1d5db; padding: 6px; text-align: left; }
        .num { text-align: right; }
    </style>
</head>
<body>
    @php
        $isNonGstDoc = (bool) ($isNonGstDocument ?? false);
        $resolvedTitle = (string) ($documentTitle ?? ($isNonGstDoc ? tally_t('tally_sync::app.books.pdf-non-gst-title', [], $locale) : (string) $voucher->voucher_type));
        $displayTitle = $locale === 'hi_IN' ? $resolvedTitle : mb_strtoupper($resolvedTitle, 'UTF-8');
        $companyGstin = trim((string) ($company->gstin ?? ''));
    @endphp

    <h2>{{ $company->name }}</h2>
    @if (! $isNonGstDoc && $companyGstin !== '')
        <div style="margin-bottom: 4px;">GSTIN: {{ $companyGstin }}</div>
    @endif
    <div><strong>{{ $displayTitle }}</strong> #{{ $voucher->voucher_number ?? 'PENDING' }} | {{ $voucher->voucher_date?->format('d-m-Y') ?? '' }}</div>
    <div style="margin-top: 6px;"><strong>Party:</strong> {{ $voucher->party_name ?? 'Cash' }}</div>

    <table>
        <thead>
            <tr>
                <th>Item</th>
                <th class="num">Qty</th>
                <th class="num">Rate</th>
                <th class="num">Amount</th>
            </tr>
        </thead>
        <tbody>
            @foreach($lines as $line)
                <tr>
                    <td>{{ $line->stock_item_name }}</td>
                    <td class="num">{{ number_format((float) $line->billed_qty, 2) }}</td>
                    <td class="num">{{ number_format((float) $line->rate, 2) }}</td>
                    <td class="num">{{ number_format((float) $line->amount, 2) }}</td>
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr>
                <td colspan="3" class="num"><strong>Total</strong></td>
                <td class="num"><strong>{{ $formattedTotal }}</strong></td>
            </tr>
        </tfoot>
    </table>

    @if($upiQrDataUri)
        <div style="margin-top: 12px;">
            <img src="{{ $upiQrDataUri }}" alt="UPI QR" style="width: 90px; height: 90px;">
        </div>
    @endif
</body>
</html>
