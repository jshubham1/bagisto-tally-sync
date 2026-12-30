<!DOCTYPE html>
<html lang="{{ $locale === 'hi_IN' ? 'hi' : 'en' }}">
<head>
    <meta charset="UTF-8">
    <style>
        body { font-family: {{ $locale === 'hi_IN' ? 'freesans' : "'DejaVu Sans'" }}, sans-serif; font-size: 11px; color: #111827; margin: 0; padding: 16px; }
        .watermark { position: fixed; top: 42%; left: 18%; font-size: 48px; color: rgba(220, 38, 38, 0.14); transform: rotate(-28deg); font-weight: bold; }
        .frame { border: 1.5px solid #111827; }
        .header { text-align: center; border-bottom: 1px solid #111827; padding: 10px; }
        .header h1 { margin: 0 0 4px 0; font-size: 16px; text-transform: uppercase; }
        .meta { width: 100%; border-collapse: collapse; }
        .meta td { border-bottom: 1px solid #111827; padding: 6px 8px; vertical-align: top; }
        .meta td.right { border-left: 1px solid #111827; width: 45%; }
        table.items { width: 100%; border-collapse: collapse; }
        table.items th, table.items td { border: 1px solid #111827; padding: 5px 6px; text-align: left; }
        table.items th { background: #f3f4f6; font-weight: bold; }
        .num { text-align: right; }
        .footer { width: 100%; border-collapse: collapse; margin-top: 8px; }
        .footer td { padding: 8px; vertical-align: top; }
        .qr-box { text-align: right; }
    </style>
</head>
<body>
    @if($isCancelled)
        <div class="watermark">CANCELLED</div>
    @elseif($isOptional)
        <div class="watermark">DRAFT / OPTIONAL</div>
    @endif

    @php
        $isNonGstDoc = (bool) ($isNonGstDocument ?? false);
        $resolvedTitle = (string) ($documentTitle ?? ($isNonGstDoc ? tally_t('tally_sync::app.books.pdf-non-gst-title', [], $locale) : strtoupper((string) $voucher->voucher_type)));
        $displayTitle = $locale === 'hi_IN' ? $resolvedTitle : mb_strtoupper($resolvedTitle, 'UTF-8');
        $companyGstin = trim((string) ($company->gstin ?? ''));
        $partyGstin = trim((string) ($voucher->party_gstin ?? ''));
    @endphp

    <div class="frame">
        <div class="header">
            <h1>{{ $company->name }}</h1>
            @if ((! $isNonGstDoc && $companyGstin !== '') || $company->state_name)
                <div>
                    @if (! $isNonGstDoc && $companyGstin !== '')
                        GSTIN: {{ $companyGstin }}
                    @endif
                    @if (! $isNonGstDoc && $companyGstin !== '' && $company->state_name)
                        |
                    @endif
                    @if ($company->state_name)
                        State: {{ $company->state_name }}
                    @endif
                </div>
            @endif
            <div style="margin-top: 4px; font-weight: bold;">{{ $displayTitle }}</div>
        </div>

        <table class="meta">
            <tr>
                <td>
                    <strong>Buyer / Party:</strong><br>
                    {{ $voucher->party_name ?? 'Cash / Counter Sale' }}<br>
                    @if (! $isNonGstDoc && $partyGstin !== '')
                        GSTIN: {{ $partyGstin }}<br>
                    @endif
                    @if ($voucher->place_of_supply)
                        Place of Supply: {{ $voucher->place_of_supply }}
                    @endif
                </td>
                <td class="right">
                    <strong>Voucher No:</strong> {{ $voucher->voucher_number ?? 'PENDING' }}<br>
                    <strong>Date:</strong> {{ $voucher->voucher_date?->format('d-M-Y') ?? '' }}<br>
                    @if($voucher->reference_no)
                        <strong>Ref No:</strong> {{ $voucher->reference_no }}
                    @endif
                </td>
            </tr>
        </table>

        <table class="items">
            <thead>
                <tr>
                    <th>#</th>
                    <th>Description of Goods</th>
                    @if (! $isNonGstDoc)
                        <th>HSN/SAC</th>
                    @endif
                    <th class="num">Qty</th>
                    <th class="num">Rate</th>
                    @if (! $isNonGstDoc)
                        <th class="num">GST %</th>
                    @endif
                    <th class="num">Amount</th>
                </tr>
            </thead>
            <tbody>
                @foreach($lines as $index => $line)
                    <tr>
                        <td>{{ $index + 1 }}</td>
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
            <tfoot>
                @if (! $isNonGstDoc)
                    <tr>
                        <td colspan="6" class="num"><strong>Taxable Value</strong></td>
                        <td class="num">{{ $formattedTaxable }}</td>
                    </tr>
                    <tr>
                        <td colspan="6" class="num"><strong>Total Tax</strong></td>
                        <td class="num">{{ $formattedTax }}</td>
                    </tr>
                @endif
                <tr>
                    <td colspan="{{ $isNonGstDoc ? 4 : 6 }}" class="num"><strong>Grand Total</strong></td>
                    <td class="num"><strong>{{ $formattedTotal }}</strong></td>
                </tr>
            </tfoot>
        </table>

        @if (! $isNonGstDoc && count($hsnRows) > 0)
            <table class="items" style="margin-top: 8px;">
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

        <table class="footer">
            <tr>
                <td>
                    @if($voucher->narration)
                        <strong>Narration:</strong> {{ $voucher->narration }}<br><br>
                    @endif
                    <strong>Declaration:</strong> Certified that the particulars given above are true and correct.
                </td>
                <td class="qr-box">
                    @if($upiQrDataUri)
                        <div><strong>Scan &amp; Pay via UPI</strong></div>
                        <img src="{{ $upiQrDataUri }}" alt="UPI QR" style="width: 96px; height: 96px; margin-top: 4px;">
                    @endif
                    <div style="margin-top: 24px;">For {{ $company->name }}<br><strong>Authorised Signatory</strong></div>
                </td>
            </tr>
        </table>
    </div>
</body>
</html>
