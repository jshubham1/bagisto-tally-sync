<!DOCTYPE html>
<html lang="{{ $locale === 'hi_IN' ? 'hi' : 'en' }}">
<head>
    <meta charset="UTF-8">
    <style>
        body { font-family: {{ $locale === 'hi_IN' ? 'freesans' : "'DejaVu Sans'" }}, sans-serif; font-size: 11px; color: #1f2937; margin: 0; padding: 20px; }
        .banner { background: #1e3a8a; color: #ffffff; padding: 14px 18px; border-radius: 6px; margin-bottom: 14px; }
        .banner h1 { margin: 0 0 4px 0; font-size: 18px; }
        .grid { width: 100%; border-collapse: collapse; margin-bottom: 14px; }
        .grid td { vertical-align: top; padding: 6px 0; }
        table.items { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
        table.items th { background: #eff6ff; color: #1e3a8a; padding: 7px; border-bottom: 2px solid #1e3a8a; text-align: left; }
        table.items td { padding: 7px; border-bottom: 1px solid #e5e7eb; }
        .num { text-align: right; }
        .totals { width: 45%; margin-left: auto; border-collapse: collapse; }
        .totals td { padding: 5px 8px; border-bottom: 1px solid #e5e7eb; }
        .grand { background: #eff6ff; font-weight: bold; font-size: 13px; color: #1e3a8a; }
        .badge { display: inline-block; padding: 2px 8px; border-radius: 4px; background: #fef3c7; color: #92400e; font-size: 10px; font-weight: bold; }
    </style>
</head>
<body>
    @php
        $isNonGstDoc = (bool) ($isNonGstDocument ?? false);
        $resolvedTitle = (string) ($documentTitle ?? ($isNonGstDoc ? tally_t('tally_sync::app.books.pdf-non-gst-title', [], $locale) : strtoupper((string) $voucher->voucher_type)));
        $displayTitle = $locale === 'hi_IN' ? $resolvedTitle : mb_strtoupper($resolvedTitle, 'UTF-8');
        $companyGstin = trim((string) ($company->gstin ?? ''));
        $partyGstin = trim((string) ($voucher->party_gstin ?? ''));
    @endphp

    <div class="banner">
        <h1>{{ $company->name }}</h1>
        @if ((! $isNonGstDoc && $companyGstin !== '') || $company->state_name)
            <div>
                @if (! $isNonGstDoc && $companyGstin !== '')
                    GSTIN: {{ $companyGstin }}
                @endif
                @if (! $isNonGstDoc && $companyGstin !== '' && $company->state_name)
                    &bull;
                @endif
                @if ($company->state_name)
                    {{ $company->state_name }}
                @endif
            </div>
        @endif
    </div>

    <table class="grid">
        <tr>
            <td>
                <strong>Billed To</strong><br>
                {{ $voucher->party_name ?? 'Cash Customer' }}<br>
                @if (! $isNonGstDoc && $partyGstin !== '')
                    GSTIN: {{ $partyGstin }}<br>
                @endif
                @if ($voucher->place_of_supply)
                    Place of Supply: {{ $voucher->place_of_supply }}
                @endif
            </td>
            <td style="text-align: right;">
                <strong>{{ $displayTitle }}</strong><br>
                No: {{ $voucher->voucher_number ?? 'DRAFT' }}<br>
                Date: {{ $voucher->voucher_date?->format('d M Y') ?? '' }}<br>
                @if($isOptional) <span class="badge">OPTIONAL DRAFT</span> @endif
                @if($isCancelled) <span class="badge">CANCELLED</span> @endif
            </td>
        </tr>
    </table>

    <table class="items">
        <thead>
            <tr>
                <th>Item</th>
                @if (! $isNonGstDoc)
                    <th>HSN</th>
                @endif
                <th class="num">Qty</th>
                <th class="num">Rate</th>
                @if (! $isNonGstDoc)
                    <th class="num">GST</th>
                @endif
                <th class="num">Amount</th>
            </tr>
        </thead>
        <tbody>
            @foreach($lines as $line)
                <tr>
                    <td>{{ $line->stock_item_name }}</td>
                    @if (! $isNonGstDoc)
                        <td>{{ $line->hsn_code ?? '-' }}</td>
                    @endif
                    <td class="num">{{ number_format((float) $line->billed_qty, 2) }} {{ $line->unit ?? '' }}</td>
                    <td class="num">{{ number_format((float) $line->rate, 2) }}</td>
                    @if (! $isNonGstDoc)
                        <td class="num">{{ number_format((float) $line->gst_rate, 2) }}%</td>
                    @endif
                    <td class="num">{{ number_format((float) $line->amount, 2) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="totals">
        @if (! $isNonGstDoc)
            <tr>
                <td>Taxable Amount</td>
                <td class="num">{{ $formattedTaxable }}</td>
            </tr>
            <tr>
                <td>GST Amount</td>
                <td class="num">{{ $formattedTax }}</td>
            </tr>
        @endif
        <tr class="grand">
            <td>Total Payable</td>
            <td class="num">{{ $formattedTotal }}</td>
        </tr>
    </table>

    @if (! $isNonGstDoc && count($hsnRows) > 0)
        <table class="items" style="margin-top: 12px;">
            <thead>
                <tr>
                    <th>HSN/SAC</th>
                    <th class="num">GST Rate</th>
                    <th class="num">Taxable Value</th>
                    <th class="num">Estimated Tax</th>
                </tr>
            </thead>
            <tbody>
                @foreach($hsnRows as $hsn)
                    <tr>
                        <td>{{ $hsn['hsn_code'] }}</td>
                        <td class="num">{{ $hsn['gst_rate'] }}%</td>
                        <td class="num">{{ $hsn['taxable_formatted'] }}</td>
                        <td class="num">{{ $hsn['tax_formatted'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if($upiQrDataUri)
        <div style="margin-top: 16px;">
            <strong>Pay Instantly via UPI:</strong><br>
            <img src="{{ $upiQrDataUri }}" alt="UPI QR" style="width: 100px; height: 100px; margin-top: 6px;">
        </div>
    @endif
</body>
</html>
