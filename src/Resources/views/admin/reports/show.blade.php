<x-admin::layouts>
    <x-slot:title>
        {{ $structuredReport['title'] ?? strtoupper(str_replace('_', ' ', $reportType)) }}
    </x-slot>

    @include('tally_sync::admin.partials.header', [
        'pageTitle' => $structuredReport['title'] ?? strtoupper(str_replace('_', ' ', $reportType)),
        'pageSubtitle' => $period['fy_label'].' ('.$period['from'].' to '.$period['to'].')',
    ])

    @if ($reportType === 'gst_summary' && ! empty($isNonGstBook))
        <div class="mb-4 flex flex-wrap items-center gap-2 rounded-xl border border-amber-300 bg-amber-50 px-4 py-2.5 text-xs font-semibold text-amber-900 dark:border-amber-700 dark:bg-amber-950/60 dark:text-amber-200">
            <span class="inline-flex rounded bg-amber-500 px-2 py-0.5 text-[10px] font-extrabold uppercase tracking-wider text-white">
                @tallyLang('tally_sync::app.books.non-gst-short')
            </span>
            <span>@tallyLang('tally_sync::app.books.reports-gst-non-gst-note')</span>
        </div>
    @endif

    <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
        <a
            href="{{ route('admin.tally_sync.reports.index') }}"
            class="secondary-button inline-flex min-h-[44px] items-center text-xs! md:min-h-[38px]"
        >
            &larr; @tallyLang('tally_sync::app.common.back')
        </a>

        <div class="flex flex-wrap items-center gap-2">
            @if ($reportType === 'gst_summary')
                <a
                    href="{{ route('admin.tally_sync.reports.export', ['reportType' => 'gst_summary', 'format' => 'csv', 'section' => 'gstr1', 'from' => $period['from'], 'to' => $period['to']]) }}"
                    class="secondary-button inline-flex min-h-[44px] items-center text-xs! md:min-h-[38px]"
                >
                    GSTR-1 CSV
                </a>
                <a
                    href="{{ route('admin.tally_sync.reports.export', ['reportType' => 'gst_summary', 'format' => 'csv', 'section' => 'gstr2', 'from' => $period['from'], 'to' => $period['to']]) }}"
                    class="secondary-button inline-flex min-h-[44px] items-center text-xs! md:min-h-[38px]"
                >
                    GSTR-2 CSV
                </a>
                <a
                    href="{{ route('admin.tally_sync.reports.export', ['reportType' => 'gst_summary', 'format' => 'csv', 'section' => 'hsn', 'from' => $period['from'], 'to' => $period['to']]) }}"
                    class="secondary-button inline-flex min-h-[44px] items-center text-xs! md:min-h-[38px]"
                >
                    HSN CSV
                </a>
                <a
                    href="{{ route('admin.tally_sync.reports.export', ['reportType' => 'gst_summary', 'format' => 'json', 'from' => $period['from'], 'to' => $period['to']]) }}"
                    class="secondary-button inline-flex min-h-[44px] items-center text-xs! md:min-h-[38px]"
                >
                    @tallyLang('tally_sync::app.common.export-json')
                </a>
                <a
                    href="{{ route('admin.tally_sync.reports.export', ['reportType' => 'gst_summary', 'format' => 'pdf', 'from' => $period['from'], 'to' => $period['to']]) }}"
                    class="primary-button inline-flex min-h-[44px] items-center text-xs! md:min-h-[38px]"
                >
                    @tallyLang('tally_sync::app.common.export-pdf')
                </a>
            @else
                <a
                    href="{{ route('admin.tally_sync.reports.export', ['reportType' => $reportType, 'format' => 'csv', 'from' => $period['from'], 'to' => $period['to'], 'axis' => $axis, 'voucher_type' => $registerType]) }}"
                    class="secondary-button inline-flex min-h-[44px] items-center text-xs! md:min-h-[38px]"
                >
                    @tallyLang('tally_sync::app.common.export-csv')
                </a>
                <a
                    href="{{ route('admin.tally_sync.reports.export', ['reportType' => $reportType, 'format' => 'pdf', 'from' => $period['from'], 'to' => $period['to'], 'axis' => $axis, 'voucher_type' => $registerType]) }}"
                    class="primary-button inline-flex min-h-[44px] items-center text-xs! md:min-h-[38px]"
                >
                    @tallyLang('tally_sync::app.common.export-pdf')
                </a>
            @endif
        </div>
    </div>

    @if ($reportData['mode'] === 'voucher_register')
        <form
            method="GET"
            action="{{ route('admin.tally_sync.reports.show', 'voucher_register') }}"
            class="box-shadow mb-4 grid grid-cols-1 gap-3 rounded-xl bg-white p-4 dark:bg-gray-900 sm:grid-cols-2 lg:grid-cols-5"
        >
            <input type="hidden" name="period_mode" value="custom" />
            <div class="min-w-0">
                <label class="mb-1 block text-[11px] font-bold uppercase text-gray-500">Register</label>
                <select
                    name="voucher_type"
                    class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                >
                    @foreach (['sales', 'purchase', 'receipt', 'payment', 'credit_note', 'debit_note', 'sales_order', 'purchase_order', 'journal', 'contra', 'all'] as $vt)
                        <option value="{{ $vt }}" @selected($registerType === $vt)>{{ strtoupper(str_replace('_', ' ', $vt)) }}</option>
                    @endforeach
                </select>
            </div>
            <div class="min-w-0">
                <label class="mb-1 block text-[11px] font-bold uppercase text-gray-500">Slice By</label>
                <select
                    name="axis"
                    class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                >
                    <option value="party" @selected($axis === 'party')>@tallyLang('tally_sync::app.reports.axis-party')</option>
                    <option value="item" @selected($axis === 'item')>@tallyLang('tally_sync::app.reports.axis-item')</option>
                    <option value="ledger_group" @selected($axis === 'ledger_group')>@tallyLang('tally_sync::app.reports.axis-ledger-group')</option>
                    <option value="stock_group" @selected($axis === 'stock_group')>@tallyLang('tally_sync::app.reports.axis-stock-group')</option>
                    <option value="month" @selected($axis === 'month')>@tallyLang('tally_sync::app.reports.axis-month')</option>
                    <option value="type" @selected($axis === 'type')>@tallyLang('tally_sync::app.reports.axis-type')</option>
                </select>
            </div>
            <div class="min-w-0">
                <label class="mb-1 block text-[11px] font-bold uppercase text-gray-500">@tallyLang('tally_sync::app.common.from-date')</label>
                <input
                    type="date"
                    name="from"
                    value="{{ $period['from'] }}"
                    class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                />
            </div>
            <div class="min-w-0">
                <label class="mb-1 block text-[11px] font-bold uppercase text-gray-500">@tallyLang('tally_sync::app.common.to-date')</label>
                <input
                    type="date"
                    name="to"
                    value="{{ $period['to'] }}"
                    class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                />
            </div>
            <div class="flex items-end">
                <button type="submit" class="primary-button min-h-[44px] w-full text-xs! md:min-h-[38px]">
                    @tallyLang('tally_sync::app.common.apply')
                </button>
            </div>
        </form>
    @elseif (in_array($reportData['mode'] ?? '', ['day_book', 'expenses', 'gst_summary', 'monthly_business_report'], true))
        <form
            method="GET"
            action="{{ route('admin.tally_sync.reports.show', $reportType) }}"
            class="box-shadow mb-4 grid grid-cols-1 gap-3 rounded-xl bg-white p-4 dark:bg-gray-900 sm:grid-cols-3"
        >
            <input type="hidden" name="period_mode" value="custom" />
            <div class="min-w-0">
                <label class="mb-1 block text-[11px] font-bold uppercase text-gray-500">@tallyLang('tally_sync::app.common.from-date')</label>
                <input
                    type="date"
                    name="from"
                    value="{{ $period['from'] }}"
                    class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                />
            </div>
            <div class="min-w-0">
                <label class="mb-1 block text-[11px] font-bold uppercase text-gray-500">@tallyLang('tally_sync::app.common.to-date')</label>
                <input
                    type="date"
                    name="to"
                    value="{{ $period['to'] }}"
                    class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                />
            </div>
            <div class="flex items-end">
                <button type="submit" class="primary-button min-h-[44px] w-full text-xs! md:min-h-[38px]">
                    @tallyLang('tally_sync::app.common.apply')
                </button>
            </div>
        </form>
    @endif

    <div class="box-shadow rounded-xl bg-white p-4 dark:bg-gray-900 sm:p-5">
        @if ($reportData['mode'] === 'snapshot' && empty($reportData['snapshot']))
            <div class="rounded-lg border border-dashed border-gray-300 bg-gray-50 p-6 text-center text-xs text-gray-500 dark:border-gray-700 dark:bg-gray-950 dark:text-gray-400">
                @tallyLang('tally_sync::app.reports.snapshot-empty')
            </div>
        @else
            @if ($reportData['mode'] === 'snapshot' && ! empty($reportData['snapshot']))
                <div class="mb-4 flex flex-wrap items-center justify-between gap-2 border-b border-gray-100 pb-3 text-xs dark:border-gray-800">
                    <div class="font-mono text-gray-500 dark:text-gray-400">
                        Fetched: {{ $reportData['snapshot']['fetched_at'] }}
                        &middot; AltMstId {{ $reportData['snapshot']['alt_mst_id'] }}
                        &middot; AltVchId {{ $reportData['snapshot']['alt_vch_id'] }}
                    </div>
                    @if ($reportData['snapshot']['is_balanced'] !== null)
                        <span class="{{ $reportData['snapshot']['is_balanced'] ? 'label-active' : 'label-canceled' }}">
                            {{ $reportData['snapshot']['is_balanced'] ? tally_t('tally_sync::app.reports.balanced-badge') : tally_t('tally_sync::app.reports.unbalanced-badge') }}
                        </span>
                    @endif
                </div>
            @endif

            @if (! empty($structuredReport['summary_cards']))
                <div class="mb-5 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    @foreach ($structuredReport['summary_cards'] as $card)
                        <div class="min-w-0 rounded-xl border border-gray-100 bg-gray-50 p-3.5 dark:border-gray-800 dark:bg-gray-800/70">
                            <div class="truncate text-[11px] font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                {{ $card['label'] ?? '' }}
                            </div>
                            <div class="mt-1 truncate font-mono text-base font-extrabold text-gray-900 dark:text-white">
                                {{ $card['value'] ?? '—' }}
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif

            @if (($structuredReport['layout'] ?? 'table') === 't_account' && (! empty($structuredReport['left_section']['rows']) || ! empty($structuredReport['right_section']['rows'])))
                <div class="mb-5 grid grid-cols-1 gap-4 lg:grid-cols-2">
                    @foreach (['left_section', 'right_section'] as $sideKey)
                        @php
                            $side = $structuredReport[$sideKey] ?? [];
                        @endphp
                        <div class="min-w-0 rounded-xl border border-gray-200 p-3.5 dark:border-gray-800">
                            <h2 class="mb-3 text-sm font-bold text-gray-900 dark:text-white">
                                {{ $side['title'] ?? '' }}
                            </h2>
                            <div class="max-w-full overflow-x-auto">
                                <table class="w-full border-collapse text-left text-xs">
                                    <thead>
                                        <tr class="border-b border-gray-200 text-gray-500 dark:border-gray-800">
                                            <th class="py-2 pr-3">Particulars</th>
                                            <th class="py-2 pr-3 text-right">Sub Amount</th>
                                            <th class="py-2 text-right">Amount</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                                        @forelse (($side['rows'] ?? []) as $row)
                                            @php
                                                $indent = (int) ($row['indent'] ?? 0);
                                                $padClass = $indent === 1 ? 'pl-5' : ($indent >= 2 ? 'pl-9' : '');
                                            @endphp
                                            <tr class="{{ ! empty($row['is_total']) ? 'bg-gray-50 font-bold dark:bg-gray-800/80' : '' }}">
                                                <td class="py-2 pr-3 {{ $padClass }} {{ $indent === 0 ? 'font-semibold text-gray-900 dark:text-gray-100' : 'text-gray-700 dark:text-gray-300' }}">
                                                    {{ $row['name'] ?? '' }}
                                                </td>
                                                <td class="py-2 pr-3 text-right font-mono text-gray-600 dark:text-gray-300">
                                                    {{ $row['sub_amount'] ?? '' }}
                                                </td>
                                                <td class="py-2 text-right font-mono font-bold text-gray-900 dark:text-white">
                                                    {{ $row['main_amount'] ?? '' }}
                                                </td>
                                            </tr>
                                        @empty
                                            <tr>
                                                <td colspan="3" class="py-6 text-center text-gray-400">—</td>
                                            </tr>
                                        @endforelse
                                    </tbody>
                                    @if (! empty($side['total']))
                                        <tfoot>
                                            <tr class="border-t-2 border-gray-300 bg-gray-50 font-bold dark:border-gray-700 dark:bg-gray-800">
                                                <td colspan="2" class="py-2.5 pr-3 text-gray-900 dark:text-white">Total</td>
                                                <td class="py-2.5 text-right font-mono text-blue-700 dark:text-blue-400">{{ $side['total'] }}</td>
                                            </tr>
                                        </tfoot>
                                    @endif
                                </table>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif

            @if (! empty($structuredReport['sections']))
                <div class="space-y-6">
                    @foreach ($structuredReport['sections'] as $section)
                        <div class="min-w-0">
                            @if (! empty($section['title']))
                                <h2 class="mb-2.5 text-sm font-bold text-gray-900 dark:text-white">
                                    {{ $section['title'] }}
                                </h2>
                            @endif

                            @if (! empty($section['notice']['message']))
                                <div class="mb-2.5 flex flex-wrap items-center justify-between gap-2 rounded-lg border border-blue-200 bg-blue-50 px-3.5 py-2.5 text-xs text-blue-900 dark:border-blue-900 dark:bg-blue-950/50 dark:text-blue-200">
                                    <span class="min-w-0 font-medium">{{ $section['notice']['message'] }}</span>
                                    <div class="flex flex-wrap items-center gap-2">
                                        @if (! empty($section['notice']['export_url']))
                                            <a
                                                href="{{ $section['notice']['export_url'] }}"
                                                class="inline-flex min-h-[36px] items-center rounded-md bg-blue-600 px-3 text-[11px] font-bold text-white hover:bg-blue-700 md:min-h-[28px]"
                                            >
                                                {{ $section['notice']['export_label'] ?? tally_t('tally_sync::app.common.export-csv') }}
                                            </a>
                                        @endif
                                        @if (! empty($section['notice']['show_all_url']))
                                            <a
                                                href="{{ $section['notice']['show_all_url'] }}"
                                                class="inline-flex min-h-[36px] items-center rounded-md border border-blue-300 bg-white px-2.5 text-[11px] font-semibold text-blue-800 hover:bg-blue-100 dark:border-blue-800 dark:bg-gray-900 dark:text-blue-200 md:min-h-[28px]"
                                            >
                                                {{ $section['notice']['show_all_label'] ?? tally_t('tally_sync::app.common.all') }}
                                            </a>
                                        @endif
                                    </div>
                                </div>
                            @endif

                            @if (empty($section['rows']))
                                <div class="rounded-lg border border-dashed border-gray-200 bg-gray-50 py-6 text-center text-xs text-gray-500 dark:border-gray-800 dark:bg-gray-950">
                                    —
                                </div>
                            @else
                                <div class="max-w-full overflow-x-auto rounded-lg border border-gray-100 dark:border-gray-800">
                                    <table class="w-full border-collapse text-left text-xs">
                                        <thead>
                                            <tr class="border-b border-gray-200 bg-gray-50 text-gray-600 dark:border-gray-800 dark:bg-gray-800/70 dark:text-gray-300">
                                                @foreach (($section['columns'] ?? []) as $col)
                                                    <th class="px-3 py-2.5 font-bold {{ ($col['align'] ?? 'left') === 'right' ? 'text-right' : 'text-left' }}">
                                                        {{ $col['label'] ?? '' }}
                                                    </th>
                                                @endforeach
                                            </tr>
                                        </thead>
                                        <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                                            @foreach ($section['rows'] as $row)
                                                <tr class="{{ ! empty($row['is_total']) ? 'bg-gray-50 font-bold dark:bg-gray-800/60' : 'hover:bg-gray-50/60 dark:hover:bg-gray-800/30' }}">
                                                    @foreach (($row['cells'] ?? []) as $idx => $cell)
                                                        @php
                                                            $isRight = ($section['columns'][$idx]['align'] ?? 'left') === 'right';
                                                            $indent = $idx === 0 ? (int) ($row['indent'] ?? 0) : 0;
                                                            $indentPad = $indent === 1 ? 'pl-6' : ($indent >= 2 ? 'pl-10' : 'pl-3');
                                                        @endphp
                                                        <td class="{{ $idx === 0 ? $indentPad.' pr-3 font-medium text-gray-900 dark:text-gray-100' : 'px-3' }} py-2.5 {{ $isRight ? 'text-right font-mono' : 'text-left' }}">
                                                            {{ $cell }}
                                                        </td>
                                                    @endforeach
                                                </tr>
                                            @endforeach
                                        </tbody>
                                        @if (! empty($section['footer']))
                                            <tfoot>
                                                <tr class="border-t-2 border-gray-300 bg-gray-50 font-bold dark:border-gray-700 dark:bg-gray-800">
                                                    @foreach ($section['footer'] as $idx => $cell)
                                                        <td class="px-3 py-2.5 {{ ($section['columns'][$idx]['align'] ?? 'left') === 'right' ? 'text-right font-mono text-blue-700 dark:text-blue-400' : 'text-left text-gray-900 dark:text-white' }}">
                                                            {{ $cell }}
                                                        </td>
                                                    @endforeach
                                                </tr>
                                            </tfoot>
                                        @endif
                                    </table>
                                </div>
                            @endif
                        </div>
                    @endforeach
                </div>
            @elseif (($structuredReport['layout'] ?? 'table') !== 't_account')
                <div class="rounded-lg border border-dashed border-gray-300 bg-gray-50 p-6 text-center text-xs text-gray-500 dark:border-gray-700 dark:bg-gray-950">
                    @tallyLang('tally_sync::app.reports.snapshot-empty')
                </div>
            @endif
        @endif
    </div>
</x-admin::layouts>
