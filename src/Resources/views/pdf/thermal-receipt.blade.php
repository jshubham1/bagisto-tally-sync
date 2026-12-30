<!DOCTYPE html>
<html lang="{{ $locale === 'hi_IN' ? 'hi' : 'en' }}">
<head>
    <meta charset="UTF-8">
    <style>
        @page { size: {{ $widthMm }}mm auto; margin: 2mm; }
        body { font-family: monospace; font-size: {{ $widthMm === 58 ? '10px' : '12px' }}; width: {{ $widthMm }}mm; margin: 0 auto; color: #000000; }
        .center { text-align: center; }
        .line { border-top: 1px dashed #000000; margin: 6px 0; }
        table { width: 100%; border-collapse: collapse; }
        td { padding: 2px 0; }
        .right { text-align: right; }
    </style>
</head>
<body>
    @php
        $isNonGstDoc = (bool) ($isNonGstDocument ?? false);
        $resolvedTitle = (string) ($documentTitle ?? ($isNonGstDoc ? tally_t('tally_sync::app.books.pdf-non-gst-title', [], $locale) : (string) $voucher->voucher_type));
        $displayTitle = $locale === 'hi_IN' ? $resolvedTitle : mb_strtoupper($resolvedTitle, 'UTF-8');
        $companyGstin = trim((string) ($company->gstin ?? ''));
    @endphp

    <div class="center">
        <strong>{{ $company->name }}</strong><br>
        @if (! $isNonGstDoc && $companyGstin !== '') GSTIN: {{ $companyGstin }}<br> @endif
        {{ $displayTitle }} #{{ $voucher->voucher_number ?? 'DRAFT' }}<br>
        {{ $voucher->voucher_date?->format('d-m-Y') ?? '' }}
    </div>
    <div class="line"></div>
    <div>Party: {{ $voucher->party_name ?? 'Cash' }}</div>
    <div class="line"></div>
    <table>
        @foreach($lines as $line)
            <tr>
                <td colspan="2">{{ $line->stock_item_name }}</td>
            </tr>
            <tr>
                <td>{{ number_format((float) $line->billed_qty, 2) }} x {{ number_format((float) $line->rate, 2) }}</td>
                <td class="right">{{ number_format((float) $line->amount, 2) }}</td>
            </tr>
        @endforeach
    </table>
    <div class="line"></div>
    <table>
        <tr>
            <td><strong>TOTAL</strong></td>
            <td class="right"><strong>{{ $formattedTotal }}</strong></td>
        </tr>
    </table>
    @if($upiQrDataUri)
        <div class="center" style="margin-top: 8px;">
            <div>Scan to Pay UPI</div>
            <img src="{{ $upiQrDataUri }}" alt="UPI QR" style="width: 96px; height: 96px;">
        </div>
    @endif
    <div class="center" style="margin-top: 8px;">Thank you for your business!</div>
</body>
</html>
