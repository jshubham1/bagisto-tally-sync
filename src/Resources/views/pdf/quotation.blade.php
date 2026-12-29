<!DOCTYPE html>
<html lang="{{ $locale === 'hi_IN' ? 'hi' : 'en' }}">
<head>
    <meta charset="UTF-8">
    <style>
        body { font-family: {{ $locale === 'hi_IN' ? 'freesans' : "'DejaVu Sans'" }}, sans-serif; font-size: 11px; color: #111827; margin: 0; padding: 18px; }
        .watermark { position: fixed; top: 42%; left: 18%; font-size: 46px; color: rgba(220, 38, 38, 0.14); transform: rotate(-28deg); font-weight: bold; }
        .frame { border: 1.5px solid #1e3a8a; }
        .header { background: #1e3a8a; color: #ffffff; padding: 12px 14px; }
        .header h1 { margin: 0 0 3px 0; font-size: 16px; }
        .header .meta { font-size: 10px; opacity: 0.92; }
        .doc-title { text-align: center; background: #eff6ff; color: #1e3a8a; font-weight: bold; font-size: 12px; padding: 6px; border-bottom: 1px solid #bfdbfe; text-transform: uppercase; letter-spacing: 0.6px; }
        table.meta-box { width: 100%; border-collapse: collapse; }
        table.meta-box td { width: 50%; padding: 8px 10px; border-bottom: 1px solid #d1d5db; vertical-align: top; }
        table.meta-box td.right { border-left: 1px solid #d1d5db; }
        table.items { width: 100%; border-collapse: collapse; }
        table.items th, table.items td { border: 1px solid #d1d5db; padding: 6px 7px; text-align: left; }
        table.items th { background: #f3f4f6; font-weight: bold; }
        .num { text-align: right; white-space: nowrap; }
        table.totals td { border: 1px solid #d1d5db; padding: 6px 8px; }
        .grand-row { background: #eff6ff; font-weight: bold; font-size: 12px; }
        table.footer { width: 100%; border-collapse: collapse; margin-top: 8px; }
        table.footer td { padding: 10px; vertical-align: top; }
        .qr-box { text-align: right; width: 38%; }
    </style>
</head>
<body>
    @if($quotation->status === 'cancelled')
        <div class="watermark">CANCELLED</div>
    @endif

    <div class="frame">
        <div class="header">
            <h1>{{ $company->name }}</h1>
            <div class="meta">
                @if($company->gstin)
                    GSTIN: {{ $company->gstin }}
                @endif
                @if($company->state_name)
                    &nbsp;|&nbsp; State: {{ $company->state_name }}
                @endif
            </div>
        </div>

        <div class="doc-title">Quotation / Estimate</div>

        <table class="meta-box">
            <tr>
                <td>
                    <strong>Prepared For:</strong><br>
                    {{ $quotation->party_name }}<br>
                    @if($quotation->party_gstin)
                        GSTIN: {{ $quotation->party_gstin }}<br>
                    @endif
                    @if($quotation->party_mobile)
                        Mobile: {{ $quotation->party_mobile }}
                    @endif
                </td>
                <td class="right">
                    <strong>Quotation No:</strong> {{ $quotation->quote_number }}<br>
                    <strong>Date:</strong> {{ $quotation->quote_date?->format('d-M-Y') ?? '' }}<br>
                    @if($quotation->valid_until)
                        <strong>Valid Until:</strong> {{ $quotation->valid_until->format('d-M-Y') }}<br>
                    @endif
                    <strong>Status:</strong> {{ strtoupper((string) $quotation->status) }}
                </td>
            </tr>
        </table>

        <table class="items">
            <thead>
                <tr>
                    <th>#</th>
                    <th>Description of Goods</th>
                    <th>HSN/SAC</th>
                    <th class="num">Qty</th>
                    <th class="num">Rate</th>
                    <th class="num">Disc %</th>
                    <th class="num">GST %</th>
                    <th class="num">Taxable</th>
                    <th class="num">Total</th>
                </tr>
            </thead>
            <tbody>
                @foreach($items as $index => $item)
                    <tr>
                        <td>{{ $index + 1 }}</td>
                        <td>{{ $item['stock_item_name'] ?? '' }}</td>
                        <td>{{ $item['hsn_code'] ?? '-' }}</td>
                        <td class="num">{{ rtrim(rtrim(number_format((float) ($item['qty'] ?? 0), 4, '.', ''), '0'), '.') }} {{ $item['unit'] ?? '' }}</td>
                        <td class="num">{{ $item['rate_formatted'] ?? '' }}</td>
                        <td class="num">{{ number_format((float) ($item['discount_pct'] ?? 0), 2) }}%</td>
                        <td class="num">{{ number_format((float) ($item['gst_rate'] ?? 0), 2) }}%</td>
                        <td class="num">{{ $item['taxable_formatted'] ?? '' }}</td>
                        <td class="num"><strong>{{ $item['total_formatted'] ?? '' }}</strong></td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                <tr>
                    <td colspan="8" class="num"><strong>Taxable Subtotal</strong></td>
                    <td class="num">{{ $formattedTaxable }}</td>
                </tr>
                <tr>
                    <td colspan="8" class="num"><strong>Estimated GST</strong></td>
                    <td class="num">{{ $formattedTax }}</td>
                </tr>
                <tr class="grand-row">
                    <td colspan="8" class="num">Estimated Grand Total</td>
                    <td class="num">{{ $formattedTotal }}</td>
                </tr>
            </tfoot>
        </table>

        @if(count($hsnRows) > 0)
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
                    @if($quotation->terms_text)
                        <strong>Terms &amp; Conditions:</strong><br>
                        {!! nl2br(e($quotation->terms_text)) !!}<br><br>
                    @endif
                    <small style="color:#4b5563;">This is a non-accounting estimate and does not constitute a GST Tax Invoice until converted.</small>
                </td>
                <td class="qr-box">
                    @if($upiQrDataUri)
                        <div><strong>Advance / Scan &amp; Pay via UPI</strong></div>
                        <img src="{{ $upiQrDataUri }}" alt="UPI QR" style="width: 96px; height: 96px; margin-top: 4px;">
                    @endif
                    <div style="margin-top: 20px;">For {{ $company->name }}<br><strong>Authorised Signatory</strong></div>
                </td>
            </tr>
        </table>
    </div>
</body>
</html>
