<!DOCTYPE html>
<html lang="{{ $locale === 'hi_IN' ? 'hi' : 'en' }}">
<head>
    <meta charset="UTF-8">
    <style>
        body { font-family: {{ $locale === 'hi_IN' ? 'freesans' : "'DejaVu Sans'" }}, sans-serif; font-size: 10.5px; color: #111827; margin: 0; padding: 18px; }
        .header { border-bottom: 2px solid #1e3a8a; padding-bottom: 8px; margin-bottom: 12px; }
        .header h1 { margin: 0 0 3px 0; font-size: 16px; color: #1e3a8a; }
        .header .sub { font-size: 11px; color: #374151; }
        .meta { font-size: 9.5px; color: #4b5563; margin-top: 4px; }
        .badge-ok { display: inline-block; padding: 2px 6px; background: #dcfce7; color: #166534; font-weight: bold; font-size: 9px; border-radius: 3px; }
        .badge-warn { display: inline-block; padding: 2px 6px; background: #fee2e2; color: #991b1b; font-weight: bold; font-size: 9px; border-radius: 3px; }
        .summary-grid { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
        .summary-grid td { border: 1px solid #d1d5db; background: #f8fafc; padding: 6px 8px; }
        .summary-label { font-size: 8.5px; text-transform: uppercase; color: #6b7280; font-weight: bold; }
        .summary-val { font-size: 12.5px; font-weight: bold; color: #111827; margin-top: 2px; }
        h2 { font-size: 12px; color: #1e3a8a; margin: 14px 0 6px 0; border-bottom: 1px solid #cbd5e1; padding-bottom: 3px; }
        table.report { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
        table.report th, table.report td { border: 1px solid #d1d5db; padding: 5px 7px; vertical-align: top; }
        table.report th { background: #f1f5f9; font-weight: bold; color: #1f2937; text-align: left; }
        table.report td.num, table.report th.num { text-align: right; white-space: nowrap; }
        table.report tr.total-row td { background: #f8fafc; font-weight: bold; border-top: 1.5px solid #475569; }
        table.t-format { width: 100%; border-collapse: collapse; margin-top: 6px; }
        table.t-format > tbody > tr > td { width: 50%; vertical-align: top; padding: 0 4px 0 0; }
        table.t-format > tbody > tr > td.right-col { padding: 0 0 0 4px; }
        .indent-1 { padding-left: 16px !important; }
        .indent-2 { padding-left: 28px !important; }
        .empty-box { border: 1px dashed #cbd5e1; background: #f8fafc; padding: 14px; text-align: center; color: #6b7280; }
        .footer-note { margin-top: 14px; border-top: 1px solid #e5e7eb; padding-top: 6px; font-size: 9px; color: #6b7280; }
    </style>
</head>
<body>
    <div class="header">
        <h1>{{ $company->name }}</h1>
        <div class="sub">
            <strong>{{ $structured['title'] }}</strong>
            &nbsp;&middot;&nbsp;
            {{ $period['fy_label'] ?? '' }} ({{ $period['from'] ?? '' }} to {{ $period['to'] ?? '' }})
        </div>
        <div class="meta">
            @if(! empty($company->gstin))
                GSTIN: {{ $company->gstin }} &nbsp;|&nbsp;
            @endif
            @if(! empty($company->state_name))
                State: {{ $company->state_name }} &nbsp;|&nbsp;
            @endif
            Generated: {{ $generatedAt }}
            @if(! empty($structured['metadata']['fetched_at']))
                &nbsp;|&nbsp; Snapshot: {{ $structured['metadata']['fetched_at'] }}
            @endif
            @if(($structured['metadata']['is_balanced'] ?? null) !== null)
                &nbsp;
                @if($structured['metadata']['is_balanced'])
                    <span class="badge-ok">BALANCED</span>
                @else
                    <span class="badge-warn">UNBALANCED</span>
                @endif
            @endif
        </div>
    </div>

    @if(! empty($structured['summary_cards']))
        <table class="summary-grid">
            <tr>
                @foreach($structured['summary_cards'] as $card)
                    <td>
                        <div class="summary-label">{{ $card['label'] }}</div>
                        <div class="summary-val">{{ $card['value'] }}</div>
                    </td>
                @endforeach
            </tr>
        </table>
    @endif

    @if(($structured['layout'] ?? 'table') === 't_account' && (! empty($structured['left_section']['rows']) || ! empty($structured['right_section']['rows'])))
        <table class="t-format">
            <tbody>
                <tr>
                    <td>
                        <h2>{{ $structured['left_section']['title'] ?? 'Debit / Liabilities' }}</h2>
                        <table class="report">
                            <thead>
                                <tr>
                                    <th>Particulars</th>
                                    <th class="num">Sub Amount</th>
                                    <th class="num">Amount</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach(($structured['left_section']['rows'] ?? []) as $row)
                                    <tr class="{{ ! empty($row['is_total']) ? 'total-row' : '' }}">
                                        <td class="{{ ($row['indent'] ?? 0) === 1 ? 'indent-1' : (($row['indent'] ?? 0) >= 2 ? 'indent-2' : '') }}">{{ $row['name'] ?? '' }}</td>
                                        <td class="num">{{ $row['sub_amount'] ?? '' }}</td>
                                        <td class="num">{{ $row['main_amount'] ?? '' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                            @if(! empty($structured['left_section']['total']))
                                <tfoot>
                                    <tr class="total-row">
                                        <td colspan="2">Total</td>
                                        <td class="num">{{ $structured['left_section']['total'] }}</td>
                                    </tr>
                                </tfoot>
                            @endif
                        </table>
                    </td>
                    <td class="right-col">
                        <h2>{{ $structured['right_section']['title'] ?? 'Credit / Assets' }}</h2>
                        <table class="report">
                            <thead>
                                <tr>
                                    <th>Particulars</th>
                                    <th class="num">Sub Amount</th>
                                    <th class="num">Amount</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach(($structured['right_section']['rows'] ?? []) as $row)
                                    <tr class="{{ ! empty($row['is_total']) ? 'total-row' : '' }}">
                                        <td class="{{ ($row['indent'] ?? 0) === 1 ? 'indent-1' : (($row['indent'] ?? 0) >= 2 ? 'indent-2' : '') }}">{{ $row['name'] ?? '' }}</td>
                                        <td class="num">{{ $row['sub_amount'] ?? '' }}</td>
                                        <td class="num">{{ $row['main_amount'] ?? '' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                            @if(! empty($structured['right_section']['total']))
                                <tfoot>
                                    <tr class="total-row">
                                        <td colspan="2">Total</td>
                                        <td class="num">{{ $structured['right_section']['total'] }}</td>
                                    </tr>
                                </tfoot>
                            @endif
                        </table>
                    </td>
                </tr>
            </tbody>
        </table>
    @endif

    @if(! empty($structured['sections']))
        @foreach($structured['sections'] as $section)
            @if(! empty($section['title']))
                <h2>{{ $section['title'] }}</h2>
            @endif

            @if(empty($section['rows']))
                <div class="empty-box">No records found for this period.</div>
            @else
                <table class="report">
                    <thead>
                        <tr>
                            @foreach(($section['columns'] ?? []) as $col)
                                <th class="{{ ($col['align'] ?? 'left') === 'right' ? 'num' : '' }}">{{ $col['label'] ?? '' }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($section['rows'] as $row)
                            <tr class="{{ ! empty($row['is_total']) ? 'total-row' : '' }}">
                                @foreach(($row['cells'] ?? []) as $idx => $cell)
                                    @php
                                        $colAlign = ($section['columns'][$idx]['align'] ?? 'left') === 'right' ? 'num' : '';
                                        $indentClass = ($idx === 0 && ($row['indent'] ?? 0) === 1) ? 'indent-1' : (($idx === 0 && ($row['indent'] ?? 0) >= 2) ? 'indent-2' : '');
                                    @endphp
                                    <td class="{{ trim($colAlign.' '.$indentClass) }}">{{ $cell }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                    @if(! empty($section['footer']))
                        <tfoot>
                            <tr class="total-row">
                                @foreach($section['footer'] as $idx => $cell)
                                    <td class="{{ ($section['columns'][$idx]['align'] ?? 'left') === 'right' ? 'num' : '' }}">{{ $cell }}</td>
                                @endforeach
                            </tr>
                        </tfoot>
                    @endif
                </table>
            @endif
        @endforeach
    @elseif(($structured['layout'] ?? 'table') !== 't_account')
        <div class="empty-box">No report data synced yet for {{ $structured['title'] }}.</div>
    @endif

    <div class="footer-note">
        Generated by OpenTally Live Sync for {{ $company->name }}.
    </div>
</body>
</html>
