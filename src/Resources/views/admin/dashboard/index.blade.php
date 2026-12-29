<x-admin::layouts>
    <x-slot:title>
        @tallyLang('tally_sync::app.dashboard.title')
    </x-slot>

    @include('tally_sync::admin.partials.header', [
        'pageTitle' => tally_t('tally_sync::app.dashboard.title'),
        'pageSubtitle' => tally_t('tally_sync::app.dashboard.subtitle'),
    ])

    @if (! $activeCompany)
        @include('tally_sync::admin.partials.empty-company')
    @else
        <div class="box-shadow mb-5 rounded-xl bg-white p-4 dark:bg-gray-900">
            <form
                id="tally-dashboard-filter-form"
                method="GET"
                action="{{ route('admin.tally_sync.dashboard.index') }}"
                class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-6"
            >
                <input
                    type="hidden"
                    id="tally-dashboard-period-mode"
                    name="period_mode"
                    value="{{ $periodMode ?? 'fy' }}"
                />
                <input
                    type="hidden"
                    name="granularity"
                    value="{{ $granularity ?? 'month' }}"
                />

                <div class="min-w-0">
                    <label class="mb-1 block text-[11px] font-bold uppercase text-gray-500">
                        @tallyLang('tally_sync::app.common.financial-year')
                    </label>
                    <select
                        id="tally-dashboard-fy"
                        name="fy"
                        class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base font-semibold text-gray-800 dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                    >
                        @foreach ($fyOptions as $option)
                            <option
                                value="{{ $option['value'] }}"
                                data-from="{{ $option['from'] }}"
                                data-to="{{ $option['to'] }}"
                                @selected(($activeFy ?? request('fy')) === $option['value'])
                            >
                                {{ $option['label'] }}
                            </option>
                        @endforeach
                    </select>
                </div>

                <div class="min-w-0">
                    <label class="mb-1 block text-[11px] font-bold uppercase text-gray-500">
                        @tallyLang('tally_sync::app.common.from-date')
                    </label>
                    <input
                        id="tally-dashboard-from"
                        type="date"
                        name="from"
                        value="{{ $period['from'] }}"
                        class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base text-gray-800 dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                    />
                </div>

                <div class="min-w-0">
                    <label class="mb-1 block text-[11px] font-bold uppercase text-gray-500">
                        @tallyLang('tally_sync::app.common.to-date')
                    </label>
                    <input
                        id="tally-dashboard-to"
                        type="date"
                        name="to"
                        value="{{ $period['to'] }}"
                        class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base text-gray-800 dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                    />
                </div>

                <div class="min-w-0">
                    <label class="mb-1 block text-[11px] font-bold uppercase text-gray-500">
                        @tallyLang('tally_sync::app.dashboard.inactive-customers')
                    </label>
                    <select
                        name="inactive_days"
                        class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base font-semibold text-gray-800 dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                    >
                        @foreach ([30, 60, 90, 120] as $days)
                            <option
                                value="{{ $days }}"
                                @selected($inactiveDays === $days)
                            >
                                {{ tally_t('tally_sync::app.dashboard.inactive-window', ['days' => $days]) }}
                            </option>
                        @endforeach
                    </select>
                </div>

                <div class="flex flex-wrap items-end gap-2 sm:col-span-2">
                    <button
                        type="submit"
                        class="primary-button min-h-[44px] flex-1 text-xs! md:min-h-[38px]"
                    >
                        @tallyLang('tally_sync::app.common.apply')
                    </button>
                    <a
                        href="{{ route('admin.tally_sync.vouchers.create') }}"
                        class="secondary-button inline-flex min-h-[44px] items-center justify-center text-xs! md:min-h-[38px]"
                    >
                        + @tallyLang('tally_sync::app.vouchers.create-bill')
                    </a>
                </div>
            </form>

            @if (! empty($periodPresets))
                <div class="mt-3 flex flex-wrap items-center gap-1.5 border-t border-gray-100 pt-3 dark:border-gray-800">
                    @foreach ($periodPresets as $presetItem)
                        <a
                            href="{{ route('admin.tally_sync.dashboard.index', ['preset' => $presetItem['key'], 'inactive_days' => $inactiveDays, 'granularity' => $granularity ?? 'month']) }}"
                            class="inline-flex min-h-[44px] items-center rounded-full border px-3 text-xs font-semibold transition-colors md:min-h-[32px] {{ request('preset') === $presetItem['key'] ? 'border-blue-600 bg-blue-600 text-white' : 'border-gray-200 bg-gray-50 text-gray-700 hover:bg-gray-100 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-200' }}"
                        >
                            {{ $presetItem['label'] }}
                        </a>
                    @endforeach
                </div>
            @endif
        </div>

        @php
            $kpiCards = [
                ['label' => 'tally_sync::app.dashboard.today-sales', 'value' => $todayKpis['sales']['formatted'] ?? '₹0.00', 'meta' => tally_t('tally_sync::app.dashboard.vouchers-count', ['count' => $todayKpis['sales']['count'] ?? 0]), 'url' => route('admin.tally_sync.vouchers.index', ['voucher_type_parent' => 'sales']), 'tone' => 'text-emerald-700 dark:text-emerald-400'],
                ['label' => 'tally_sync::app.dashboard.total-sales', 'value' => $kpis['sales']['formatted'] ?? '₹0.00', 'meta' => tally_t('tally_sync::app.dashboard.vouchers-count', ['count' => $kpis['sales']['count'] ?? 0]), 'url' => route('admin.tally_sync.vouchers.index', ['voucher_type_parent' => 'sales']), 'tone' => 'text-blue-700 dark:text-blue-400'],
                ['label' => 'tally_sync::app.dashboard.total-purchase', 'value' => $kpis['purchase']['formatted'] ?? '₹0.00', 'meta' => tally_t('tally_sync::app.dashboard.vouchers-count', ['count' => $kpis['purchase']['count'] ?? 0]), 'url' => route('admin.tally_sync.vouchers.index', ['voucher_type_parent' => 'purchase']), 'tone' => 'text-slate-900 dark:text-white'],
                ['label' => 'tally_sync::app.dashboard.receipts', 'value' => $kpis['receipts']['formatted'] ?? '₹0.00', 'meta' => tally_t('tally_sync::app.dashboard.vouchers-count', ['count' => $kpis['receipts']['count'] ?? 0]), 'url' => route('admin.tally_sync.vouchers.index', ['voucher_type_parent' => 'receipt']), 'tone' => 'text-emerald-700 dark:text-emerald-400'],
                ['label' => 'tally_sync::app.dashboard.payments', 'value' => $kpis['payments']['formatted'] ?? '₹0.00', 'meta' => tally_t('tally_sync::app.dashboard.vouchers-count', ['count' => $kpis['payments']['count'] ?? 0]), 'url' => route('admin.tally_sync.vouchers.index', ['voucher_type_parent' => 'payment']), 'tone' => 'text-amber-700 dark:text-amber-400'],
                ['label' => 'tally_sync::app.dashboard.receivables', 'value' => $kpis['receivables']['formatted'] ?? '₹0.00', 'meta' => tally_t('tally_sync::app.dashboard.ledgers-count', ['count' => $kpis['receivables']['count'] ?? 0]), 'url' => route('admin.tally_sync.receivables.index', ['bill_type' => 'receivable']), 'tone' => 'text-rose-700 dark:text-rose-400'],
                ['label' => 'tally_sync::app.dashboard.payables', 'value' => $kpis['payables']['formatted'] ?? '₹0.00', 'meta' => tally_t('tally_sync::app.dashboard.ledgers-count', ['count' => $kpis['payables']['count'] ?? 0]), 'url' => route('admin.tally_sync.receivables.index', ['bill_type' => 'payable']), 'tone' => 'text-orange-700 dark:text-orange-400'],
                ['label' => 'tally_sync::app.dashboard.cash-bank', 'value' => $kpis['cash_bank']['formatted'] ?? '₹0.00', 'meta' => tally_t('tally_sync::app.dashboard.ledgers-count', ['count' => $kpis['cash_bank']['count'] ?? 0]), 'url' => route('admin.tally_sync.reports.show', 'cash_bank'), 'tone' => 'text-teal-700 dark:text-teal-400'],
                ['label' => 'tally_sync::app.dashboard.expenses', 'value' => $kpis['expenses']['formatted'] ?? '₹0.00', 'meta' => $period['fy_label'], 'url' => route('admin.tally_sync.reports.show', 'expenses'), 'tone' => 'text-purple-700 dark:text-purple-400'],
                ['label' => 'tally_sync::app.dashboard.sales-orders', 'value' => $kpis['sales_orders']['formatted'] ?? '₹0.00', 'meta' => tally_t('tally_sync::app.dashboard.vouchers-count', ['count' => $kpis['sales_orders']['count'] ?? 0]), 'url' => route('admin.tally_sync.reports.show', 'pending_sales_orders'), 'tone' => 'text-indigo-700 dark:text-indigo-400'],
                ['label' => 'tally_sync::app.dashboard.purchase-orders', 'value' => $kpis['purchase_orders']['formatted'] ?? '₹0.00', 'meta' => tally_t('tally_sync::app.dashboard.vouchers-count', ['count' => $kpis['purchase_orders']['count'] ?? 0]), 'url' => route('admin.tally_sync.reports.show', 'pending_purchase_orders'), 'tone' => 'text-cyan-700 dark:text-cyan-400'],
                ['label' => 'tally_sync::app.dashboard.delivery-notes', 'value' => $kpis['delivery_notes']['formatted'] ?? '₹0.00', 'meta' => tally_t('tally_sync::app.dashboard.vouchers-count', ['count' => $kpis['delivery_notes']['count'] ?? 0]), 'url' => route('admin.tally_sync.vouchers.index', ['voucher_type_parent' => 'delivery_note']), 'tone' => 'text-gray-800 dark:text-gray-200'],
            ];
        @endphp

        <div class="mb-5 grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-6">
            @foreach ($kpiCards as $card)
                <a
                    href="{{ $card['url'] }}"
                    class="box-shadow min-w-0 rounded-xl bg-white p-3.5 transition-shadow hover:shadow-md dark:bg-gray-900 sm:p-4"
                >
                    <div class="truncate text-[11px] font-bold uppercase tracking-wider text-gray-500 dark:text-gray-400">
                        @tallyLang($card['label'])
                    </div>
                    <div class="mt-1.5 truncate font-mono text-base font-extrabold sm:text-lg {{ $card['tone'] }}">
                        {{ $card['value'] }}
                    </div>
                    <div class="mt-1 truncate text-[11px] text-gray-500 dark:text-gray-400">
                        {{ $card['meta'] }}
                    </div>
                </a>
            @endforeach
        </div>

        @php
            $chartLabels = array_map(static fn (array $row): string => (string) $row['period'], $series);
            $chartDatasets = [
                [
                    'label' => tally_t('tally_sync::app.dashboard.total-sales'),
                    'data' => array_map(static fn (array $row): float => round(((int) ($row['sales_paise'] ?? 0)) / 100, 2), $series),
                    'backgroundColor' => '#2563EB',
                ],
                [
                    'label' => tally_t('tally_sync::app.dashboard.receipts'),
                    'data' => array_map(static fn (array $row): float => round(((int) ($row['receipt_paise'] ?? 0)) / 100, 2), $series),
                    'backgroundColor' => '#16A34A',
                ],
            ];

            if (! empty($canViewPurchaseCost)) {
                $chartDatasets[] = [
                    'label' => tally_t('tally_sync::app.dashboard.total-purchase'),
                    'data' => array_map(static fn (array $row): float => round(((int) ($row['purchase_paise'] ?? 0)) / 100, 2), $series),
                    'backgroundColor' => '#D97706',
                ];
            }

            $chartDatasets[] = [
                'label' => tally_t('tally_sync::app.dashboard.payments'),
                'data' => array_map(static fn (array $row): float => round(((int) ($row['payment_paise'] ?? 0)) / 100, 2), $series),
                'backgroundColor' => '#7C3AED',
            ];
        @endphp

        <div class="mb-5 grid grid-cols-1 gap-4 lg:grid-cols-3">
            <div class="box-shadow min-w-0 rounded-xl bg-white p-4 dark:bg-gray-900 lg:col-span-2">
                <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                    <h2 class="text-sm font-bold text-gray-900 dark:text-white">
                        @tallyLang('tally_sync::app.dashboard.comparative-chart')
                    </h2>
                    <div class="flex flex-wrap items-center gap-1.5">
                        <span class="text-xs font-medium text-gray-500">{{ $period['fy_label'] }}</span>
                        <a
                            href="{{ route('admin.tally_sync.dashboard.index', array_merge(request()->query(), ['granularity' => 'month'])) }}"
                            class="inline-flex min-h-[44px] items-center rounded-md border px-2.5 text-xs font-semibold md:min-h-[30px] {{ ($granularity ?? 'month') === 'month' ? 'border-blue-600 bg-blue-600 text-white' : 'border-gray-300 bg-white text-gray-700 dark:border-gray-700 dark:bg-gray-950 dark:text-gray-200' }}"
                        >
                            Month
                        </a>
                        <a
                            href="{{ route('admin.tally_sync.dashboard.index', array_merge(request()->query(), ['granularity' => 'day'])) }}"
                            class="inline-flex min-h-[44px] items-center rounded-md border px-2.5 text-xs font-semibold md:min-h-[30px] {{ ($granularity ?? 'month') === 'day' ? 'border-blue-600 bg-blue-600 text-white' : 'border-gray-300 bg-white text-gray-700 dark:border-gray-700 dark:bg-gray-950 dark:text-gray-200' }}"
                        >
                            Day
                        </a>
                    </div>
                </div>

                <v-opentally-chart
                    canvas-id="tally-pulse-sales-collections"
                    chart-type="bar"
                    :labels='@json($chartLabels)'
                    :datasets='@json($chartDatasets)'
                    :height="280"
                ></v-opentally-chart>
            </div>

            <div class="flex min-w-0 flex-col gap-4">
                <div class="box-shadow rounded-xl bg-white p-4 dark:bg-gray-900">
                    <h2 class="mb-3 text-sm font-bold text-gray-900 dark:text-white">
                        @tallyLang('tally_sync::app.dashboard.variance-insights')
                    </h2>
                    <div class="space-y-2">
                        @foreach ($insights as $insight)
                            @if (($insight['type'] ?? '') === 'negative_stock_alert')
                                <div class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs font-semibold text-rose-800 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-200">
                                    @tallyLang('tally_sync::app.stock.negative-alert'): {{ $insight['count'] }}
                                </div>
                            @else
                                <div class="flex items-center justify-between rounded-lg bg-gray-50 px-3 py-2 text-xs dark:bg-gray-800">
                                    <span class="font-semibold capitalize text-gray-700 dark:text-gray-200">{{ $insight['metric'] }}</span>
                                    <span class="font-mono font-bold {{ ($insight['direction'] ?? 'flat') === 'up' ? 'text-emerald-600' : (($insight['direction'] ?? 'flat') === 'down' ? 'text-rose-600' : 'text-gray-500') }}">
                                        {{ ($insight['pct_change'] ?? 0) >= 0 ? '+' : '' }}{{ $insight['pct_change'] ?? 0 }}%
                                    </span>
                                </div>
                            @endif
                        @endforeach
                    </div>
                </div>

                <div class="box-shadow rounded-xl bg-white p-4 dark:bg-gray-900">
                    <h2 class="mb-3 text-sm font-bold text-gray-900 dark:text-white">
                        @tallyLang('tally_sync::app.dashboard.low-stock-demand')
                    </h2>
                    @forelse ($demandAlerts as $alert)
                        <div class="mb-2 flex items-center justify-between gap-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs dark:border-amber-900 dark:bg-amber-950/40">
                            <span class="truncate font-semibold text-amber-900 dark:text-amber-200">
                                {{ $alert['stock_item_name'] ?? ($alert['name'] ?? ($alert['sku'] ?? 'Item')) }}
                            </span>
                            <span class="shrink-0 font-mono font-bold text-amber-800 dark:text-amber-300">
                                {{ $alert['closing_qty'] ?? 0 }} / {{ $alert['inquiry_count'] ?? ($alert['demand_count'] ?? 0) }}
                            </span>
                        </div>
                    @empty
                        <p class="text-xs text-gray-500 dark:text-gray-400">
                            @tallyLang('tally_sync::app.dashboard.no-demand-alerts')
                        </p>
                    @endforelse
                </div>
            </div>
        </div>

        <div class="mb-5 grid grid-cols-1 gap-4 lg:grid-cols-3">
            <div class="box-shadow min-w-0 rounded-xl bg-white p-4 dark:bg-gray-900">
                <h2 class="mb-3 text-sm font-bold text-gray-900 dark:text-white">@tallyLang('tally_sync::app.dashboard.top-customers')</h2>
                <div class="space-y-2 text-xs">
                    @forelse ($topCustomers as $row)
                        <div class="flex items-center justify-between gap-2 border-b border-gray-100 pb-2 dark:border-gray-800">
                            @if (! empty($row['ledger_id']))
                                <a href="{{ route('admin.tally_sync.parties.view', $row['ledger_id']) }}" class="truncate font-medium text-blue-700 hover:underline dark:text-blue-400">
                                    {{ $row['party_name'] }}
                                </a>
                            @else
                                <span class="truncate font-medium text-gray-800 dark:text-gray-200">{{ $row['party_name'] }}</span>
                            @endif
                            <span class="shrink-0 font-mono font-bold">{{ \OpenTally\BagistoTallySync\Support\PaiseFormatter::formatInr((int) ($row['total_amount_paise'] ?? 0)) }}</span>
                        </div>
                    @empty
                        <p class="text-gray-400">—</p>
                    @endforelse
                </div>
            </div>

            <div class="box-shadow min-w-0 rounded-xl bg-white p-4 dark:bg-gray-900">
                <h2 class="mb-3 text-sm font-bold text-gray-900 dark:text-white">@tallyLang('tally_sync::app.dashboard.top-suppliers')</h2>
                <div class="space-y-2 text-xs">
                    @forelse ($topSuppliers as $row)
                        <div class="flex items-center justify-between gap-2 border-b border-gray-100 pb-2 dark:border-gray-800">
                            @if (! empty($row['ledger_id']))
                                <a href="{{ route('admin.tally_sync.parties.view', $row['ledger_id']) }}" class="truncate font-medium text-blue-700 hover:underline dark:text-blue-400">
                                    {{ $row['party_name'] }}
                                </a>
                            @else
                                <span class="truncate font-medium text-gray-800 dark:text-gray-200">{{ $row['party_name'] }}</span>
                            @endif
                            <span class="shrink-0 font-mono font-bold">
                                {{ ($row['total_amount_paise'] ?? null) === null ? tally_t('tally_sync::app.common.restricted') : \OpenTally\BagistoTallySync\Support\PaiseFormatter::formatInr((int) $row['total_amount_paise']) }}
                            </span>
                        </div>
                    @empty
                        <p class="text-gray-400">—</p>
                    @endforelse
                </div>
            </div>

            <div class="box-shadow min-w-0 rounded-xl bg-white p-4 dark:bg-gray-900">
                <h2 class="mb-3 text-sm font-bold text-gray-900 dark:text-white">@tallyLang('tally_sync::app.dashboard.top-items')</h2>
                <div class="space-y-2 text-xs">
                    @forelse ($topItems as $row)
                        <div class="flex items-center justify-between gap-2 border-b border-gray-100 pb-2 dark:border-gray-800">
                            <span class="truncate font-medium text-gray-800 dark:text-gray-200">{{ $row['stock_item_name'] }}</span>
                            <span class="shrink-0 font-mono font-bold">{{ \OpenTally\BagistoTallySync\Support\PaiseFormatter::formatInr((int) ($row['total_amount_paise'] ?? 0)) }}</span>
                        </div>
                    @empty
                        <p class="text-gray-400">—</p>
                    @endforelse
                </div>
            </div>
        </div>

        <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
            <div class="box-shadow min-w-0 rounded-xl bg-white p-4 dark:bg-gray-900">
                <h2 class="mb-3 text-sm font-bold text-gray-900 dark:text-white">
                    @tallyLang('tally_sync::app.dashboard.inactive-customers') ({{ $inactiveDays }}d+)
                </h2>
                <div class="max-w-full overflow-x-auto">
                    <table class="w-full border-collapse text-left text-xs">
                        <thead>
                            <tr class="border-b border-gray-200 text-gray-500 dark:border-gray-800">
                                <th class="py-2 pr-3">@tallyLang('tally_sync::app.common.party')</th>
                                <th class="py-2 pr-3">@tallyLang('tally_sync::app.common.date')</th>
                                <th class="py-2 text-right">@tallyLang('tally_sync::app.parties.col-balance')</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                            @forelse ($inactiveCustomers as $cust)
                                <tr>
                                    <td class="py-2 pr-3 font-medium">{{ $cust['name'] }}</td>
                                    <td class="py-2 pr-3 text-gray-500">{{ $cust['last_sale_date'] ?? '—' }}</td>
                                    <td class="py-2 text-right font-mono">{{ \OpenTally\BagistoTallySync\Support\SignPresenter::presentFromPaise((int) $cust['closing_balance_paise']) }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="3" class="py-4 text-center text-gray-400">—</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="box-shadow min-w-0 rounded-xl bg-white p-4 dark:bg-gray-900">
                <h2 class="mb-3 text-sm font-bold text-gray-900 dark:text-white">
                    @tallyLang('tally_sync::app.dashboard.inactive-items') ({{ $inactiveDays }}d+)
                </h2>
                <div class="max-w-full overflow-x-auto">
                    <table class="w-full border-collapse text-left text-xs">
                        <thead>
                            <tr class="border-b border-gray-200 text-gray-500 dark:border-gray-800">
                                <th class="py-2 pr-3">@tallyLang('tally_sync::app.stock.col-name')</th>
                                <th class="py-2 pr-3 text-right">@tallyLang('tally_sync::app.stock.col-qty')</th>
                                <th class="py-2 text-right">@tallyLang('tally_sync::app.stock.col-value')</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                            @forelse ($inactiveItems as $item)
                                <tr>
                                    <td class="py-2 pr-3 font-medium">{{ $item['name'] }}</td>
                                    <td class="py-2 pr-3 text-right font-mono">{{ rtrim(rtrim((string) $item['closing_qty'], '0'), '.') ?: '0' }}</td>
                                    <td class="py-2 text-right font-mono">
                                        {{ ($item['closing_value_paise'] ?? null) === null ? tally_t('tally_sync::app.common.restricted') : \OpenTally\BagistoTallySync\Support\PaiseFormatter::formatInr((int) $item['closing_value_paise']) }}
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="3" class="py-4 text-center text-gray-400">—</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    @endif

    @pushOnce('scripts')
        <script>
            document.addEventListener('DOMContentLoaded', function () {
                const form = document.getElementById('tally-dashboard-filter-form');
                const fySelect = document.getElementById('tally-dashboard-fy');
                const fromInput = document.getElementById('tally-dashboard-from');
                const toInput = document.getElementById('tally-dashboard-to');
                const modeInput = document.getElementById('tally-dashboard-period-mode');

                if (fySelect && form) {
                    fySelect.addEventListener('change', function () {
                        const selected = fySelect.options[fySelect.selectedIndex];

                        if (modeInput) {
                            modeInput.value = 'fy';
                        }

                        if (fromInput) {
                            fromInput.value = selected?.dataset?.from || '';
                        }

                        if (toInput) {
                            toInput.value = selected?.dataset?.to || '';
                        }

                        form.submit();
                    });
                }

                [fromInput, toInput].forEach(function (el) {
                    if (el && modeInput) {
                        el.addEventListener('change', function () {
                            modeInput.value = 'custom';
                        });
                    }
                });
            });
        </script>
    @endPushOnce

    @include('tally_sync::admin.partials.chart-component')
</x-admin::layouts>
