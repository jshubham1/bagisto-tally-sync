<x-admin::layouts>
    <x-slot:title>
        {{ strtoupper(str_replace('_', ' ', $reportType)) }}
    </x-slot>

    @include('tally_sync::admin.partials.header', [
        'pageTitle' => strtoupper(str_replace('_', ' ', $reportType)),
        'pageSubtitle' => $period['fy_label'].' ('.$period['from'].' to '.$period['to'].')',
    ])

    <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
        <a href="{{ route('admin.tally_sync.reports.index') }}" class="secondary-button min-h-[38px] text-xs!">
            &larr; @tallyLang('tally_sync::app.common.back')
        </a>

        <div class="flex flex-wrap items-center gap-2">
            @if ($reportType === 'gst_summary')
                <a href="{{ route('admin.tally_sync.reports.export', ['reportType' => 'gst_summary', 'format' => 'csv', 'section' => 'gstr1', 'from' => $period['from'], 'to' => $period['to']]) }}" class="secondary-button min-h-[38px] text-xs!">GSTR-1 CSV</a>
                <a href="{{ route('admin.tally_sync.reports.export', ['reportType' => 'gst_summary', 'format' => 'csv', 'section' => 'gstr2', 'from' => $period['from'], 'to' => $period['to']]) }}" class="secondary-button min-h-[38px] text-xs!">GSTR-2 CSV</a>
                <a href="{{ route('admin.tally_sync.reports.export', ['reportType' => 'gst_summary', 'format' => 'csv', 'section' => 'hsn', 'from' => $period['from'], 'to' => $period['to']]) }}" class="secondary-button min-h-[38px] text-xs!">HSN CSV</a>
                <a href="{{ route('admin.tally_sync.reports.export', ['reportType' => 'gst_summary', 'format' => 'json', 'from' => $period['from'], 'to' => $period['to']]) }}" class="primary-button min-h-[38px] text-xs!">@tallyLang('tally_sync::app.common.export-json')</a>
            @else
                <a href="{{ route('admin.tally_sync.reports.export', ['reportType' => $reportType, 'format' => 'csv', 'from' => $period['from'], 'to' => $period['to'], 'axis' => $axis, 'voucher_type' => $registerType]) }}" class="secondary-button min-h-[38px] text-xs!">@tallyLang('tally_sync::app.common.export-csv')</a>
                <a href="{{ route('admin.tally_sync.reports.export', ['reportType' => $reportType, 'format' => 'pdf', 'from' => $period['from'], 'to' => $period['to'], 'axis' => $axis, 'voucher_type' => $registerType]) }}" class="primary-button min-h-[38px] text-xs!">@tallyLang('tally_sync::app.common.export-pdf')</a>
            @endif
        </div>
    </div>

    @if ($reportData['mode'] === 'voucher_register')
        <form
            method="GET"
            action="{{ route('admin.tally_sync.reports.show', 'voucher_register') }}"
            class="box-shadow mb-4 flex flex-wrap items-end gap-3 rounded-xl bg-white p-4 dark:bg-gray-900"
        >
            <div>
                <label class="mb-1 block text-[11px] font-bold text-gray-500">Register</label>
                <select name="voucher_type" class="min-h-[38px] rounded-lg border border-gray-300 bg-white px-3 text-xs dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100">
                    @foreach (['sales', 'purchase', 'receipt', 'payment', 'credit_note', 'debit_note', 'sales_order', 'purchase_order', 'all'] as $vt)
                        <option value="{{ $vt }}" @selected($registerType === $vt)>{{ strtoupper(str_replace('_', ' ', $vt)) }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="mb-1 block text-[11px] font-bold text-gray-500">Slice By</label>
                <select name="axis" class="min-h-[38px] rounded-lg border border-gray-300 bg-white px-3 text-xs dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100">
                    <option value="party" @selected($axis === 'party')>@tallyLang('tally_sync::app.reports.axis-party')</option>
                    <option value="item" @selected($axis === 'item')>@tallyLang('tally_sync::app.reports.axis-item')</option>
                    <option value="ledger_group" @selected($axis === 'ledger_group')>@tallyLang('tally_sync::app.reports.axis-ledger-group')</option>
                    <option value="stock_group" @selected($axis === 'stock_group')>@tallyLang('tally_sync::app.reports.axis-stock-group')</option>
                    <option value="month" @selected($axis === 'month')>@tallyLang('tally_sync::app.reports.axis-month')</option>
                    <option value="type" @selected($axis === 'type')>@tallyLang('tally_sync::app.reports.axis-type')</option>
                </select>
            </div>
            <input type="date" name="from" value="{{ $period['from'] }}" class="min-h-[38px] rounded-lg border border-gray-300 bg-white px-3 text-xs dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100" />
            <input type="date" name="to" value="{{ $period['to'] }}" class="min-h-[38px] rounded-lg border border-gray-300 bg-white px-3 text-xs dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100" />
            <button type="submit" class="primary-button min-h-[38px] text-xs!">@tallyLang('tally_sync::app.common.apply')</button>
        </form>
    @endif

    <div class="box-shadow rounded-xl bg-white p-5 dark:bg-gray-900">
        @if ($reportData['mode'] === 'snapshot')
            @if (! $reportData['snapshot'])
                <p class="text-xs text-gray-500">@tallyLang('tally_sync::app.reports.snapshot-empty')</p>
            @else
                <div class="mb-4 flex flex-wrap items-center justify-between gap-2 text-xs">
                    <div class="font-mono text-gray-500">
                        Fetched: {{ $reportData['snapshot']['fetched_at'] }} &middot; AltMstId {{ $reportData['snapshot']['alt_mst_id'] }} &middot; AltVchId {{ $reportData['snapshot']['alt_vch_id'] }}
                    </div>
                    @if ($reportData['snapshot']['is_balanced'] !== null)
                        <span class="{{ $reportData['snapshot']['is_balanced'] ? 'label-active' : 'label-canceled' }}">
                            {{ $reportData['snapshot']['is_balanced'] ? tally_t('tally_sync::app.reports.balanced-badge') : tally_t('tally_sync::app.reports.unbalanced-badge') }}
                        </span>
                    @endif
                </div>
                <pre class="max-h-[560px] overflow-auto rounded-lg bg-gray-50 p-4 font-mono text-xs text-gray-800 dark:bg-gray-950 dark:text-gray-200">{{ json_encode($reportData['snapshot']['payload'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
            @endif
        @elseif ($reportData['mode'] === 'gst_summary')
            <div class="mb-4 grid grid-cols-2 gap-3 sm:grid-cols-4">
                <div class="rounded-lg bg-gray-50 p-3 dark:bg-gray-800">
                    <div class="text-[11px] font-bold text-gray-500">GSTR-1 Output Tax</div>
                    <div class="mt-1 font-mono text-base font-extrabold">{{ \OpenTally\BagistoTallySync\Support\PaiseFormatter::formatInr((int) ($reportData['gstr1']['totals']['tax_paise'] ?? 0)) }}</div>
                </div>
                <div class="rounded-lg bg-gray-50 p-3 dark:bg-gray-800">
                    <div class="text-[11px] font-bold text-gray-500">GSTR-2 Input Tax</div>
                    <div class="mt-1 font-mono text-base font-extrabold">{{ \OpenTally\BagistoTallySync\Support\PaiseFormatter::formatInr((int) ($reportData['gstr2']['totals']['tax_paise'] ?? 0)) }}</div>
                </div>
                <div class="rounded-lg bg-gray-50 p-3 dark:bg-gray-800">
                    <div class="text-[11px] font-bold text-gray-500">GSTR-3B Net Payable</div>
                    <div class="mt-1 font-mono text-base font-extrabold text-blue-700 dark:text-blue-400">{{ \OpenTally\BagistoTallySync\Support\PaiseFormatter::formatInr((int) ($reportData['gstr3b']['net_total_payable_paise'] ?? 0)) }}</div>
                </div>
                <div class="rounded-lg bg-gray-50 p-3 dark:bg-gray-800">
                    <div class="text-[11px] font-bold text-gray-500">HSN Lines</div>
                    <div class="mt-1 font-mono text-base font-extrabold">{{ count($reportData['hsn_summary'] ?? []) }}</div>
                </div>
            </div>

            <div class="max-w-full overflow-x-auto">
                <table class="w-full border-collapse text-left text-xs">
                    <thead>
                        <tr class="border-b border-gray-200 text-gray-500 dark:border-gray-800">
                            <th class="py-2 pr-3">HSN</th>
                            <th class="py-2 pr-3">UQC</th>
                            <th class="py-2 pr-3 text-right">GST %</th>
                            <th class="py-2 pr-3 text-right">Qty</th>
                            <th class="py-2 pr-3 text-right">Taxable</th>
                            <th class="py-2 text-right">Est. Tax</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                        @forelse ($reportData['hsn_summary'] ?? [] as $row)
                            <tr>
                                <td class="py-2 pr-3 font-mono font-bold">{{ $row['hsn_code'] }}</td>
                                <td class="py-2 pr-3">{{ $row['uqc'] }}</td>
                                <td class="py-2 pr-3 text-right font-mono">{{ $row['gst_rate'] }}%</td>
                                <td class="py-2 pr-3 text-right font-mono">{{ $row['total_qty'] }}</td>
                                <td class="py-2 pr-3 text-right font-mono">{{ \OpenTally\BagistoTallySync\Support\PaiseFormatter::formatInr((int) $row['taxable_paise']) }}</td>
                                <td class="py-2 text-right font-mono font-bold">{{ \OpenTally\BagistoTallySync\Support\PaiseFormatter::formatInr((int) $row['estimated_tax_paise']) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="py-6 text-center text-gray-400">—</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        @elseif ($reportData['mode'] === 'expenses')
            <div class="mb-4 grid grid-cols-1 gap-3 sm:grid-cols-3">
                <div class="rounded-lg bg-gray-50 p-3 dark:bg-gray-800">
                    <div class="text-[11px] font-bold text-gray-500">Direct Expenses</div>
                    <div class="mt-1 font-mono text-base font-extrabold">{{ \OpenTally\BagistoTallySync\Support\PaiseFormatter::formatInr((int) $reportData['direct_paise']) }}</div>
                </div>
                <div class="rounded-lg bg-gray-50 p-3 dark:bg-gray-800">
                    <div class="text-[11px] font-bold text-gray-500">Indirect Expenses</div>
                    <div class="mt-1 font-mono text-base font-extrabold">{{ \OpenTally\BagistoTallySync\Support\PaiseFormatter::formatInr((int) $reportData['indirect_paise']) }}</div>
                </div>
                <div class="rounded-lg bg-gray-50 p-3 dark:bg-gray-800">
                    <div class="text-[11px] font-bold text-gray-500">Total Expenses</div>
                    <div class="mt-1 font-mono text-base font-extrabold">{{ \OpenTally\BagistoTallySync\Support\PaiseFormatter::formatInr((int) $reportData['total_paise']) }}</div>
                </div>
            </div>
            <div class="max-w-full overflow-x-auto">
                <table class="w-full border-collapse text-left text-xs">
                    <thead>
                        <tr class="border-b border-gray-200 text-gray-500 dark:border-gray-800">
                            <th class="py-2 pr-3">Ledger</th>
                            <th class="py-2 pr-3">Group</th>
                            <th class="py-2 pr-3">Type</th>
                            <th class="py-2 text-right">Amount</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                        @forelse ($reportData['items'] ?? [] as $item)
                            <tr>
                                <td class="py-2 pr-3 font-medium">{{ $item['ledger_name'] }}</td>
                                <td class="py-2 pr-3 text-gray-500">{{ $item['parent_group'] }}</td>
                                <td class="py-2 pr-3 uppercase">{{ $item['classification'] }}</td>
                                <td class="py-2 text-right font-mono font-bold">{{ \OpenTally\BagistoTallySync\Support\PaiseFormatter::formatInr((int) $item['amount_paise']) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="py-6 text-center text-gray-400">—</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        @elseif ($reportData['mode'] === 'voucher_register')
            <div class="max-w-full overflow-x-auto">
                <table class="w-full border-collapse text-left text-xs">
                    <thead>
                        <tr class="border-b border-gray-200 text-gray-500 dark:border-gray-800">
                            <th class="py-2 pr-3">Dimension</th>
                            <th class="py-2 pr-3 text-right">Entries</th>
                            <th class="py-2 text-right">Total Amount</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                        @forelse ($reportData['rows'] ?? [] as $row)
                            <tr>
                                <td class="py-2 pr-3 font-medium">{{ $row['label'] }}</td>
                                <td class="py-2 pr-3 text-right font-mono">{{ $row['entry_count'] }}</td>
                                <td class="py-2 text-right font-mono font-bold">{{ $row['total_amount'] }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="3" class="py-6 text-center text-gray-400">—</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        @else
            <pre class="max-h-[560px] overflow-auto rounded-lg bg-gray-50 p-4 font-mono text-xs text-gray-800 dark:bg-gray-950 dark:text-gray-200">{{ json_encode($reportData, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
        @endif
    </div>
</x-admin::layouts>
