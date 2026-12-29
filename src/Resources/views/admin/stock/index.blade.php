<x-admin::layouts>
    <x-slot:title>
        @tallyLang('tally_sync::app.stock.title')
    </x-slot>

    @include('tally_sync::admin.partials.header', [
        'pageTitle' => tally_t('tally_sync::app.stock.title'),
        'pageSubtitle' => tally_t('tally_sync::app.stock.subtitle'),
    ])

    @if (! $activeCompany)
        @include('tally_sync::admin.partials.empty-company')
    @else
        <div class="mb-4 grid grid-cols-2 gap-3 sm:grid-cols-4">
            <a href="{{ route('admin.tally_sync.stock.index') }}" class="box-shadow min-w-0 rounded-xl bg-white p-3.5 transition-shadow hover:shadow-md dark:bg-gray-900">
                <div class="truncate text-[11px] font-bold uppercase text-gray-500">@tallyLang('tally_sync::app.stock.tab-items')</div>
                <div class="mt-1 font-mono text-xl font-extrabold">{{ $summary['total'] }}</div>
            </a>
            <a href="{{ route('admin.tally_sync.stock.index', ['stock_filter' => 'in_stock']) }}" class="box-shadow min-w-0 rounded-xl bg-white p-3.5 transition-shadow hover:shadow-md dark:bg-gray-900">
                <div class="truncate text-[11px] font-bold uppercase text-emerald-600">@tallyLang('tally_sync::app.stock.in-stock')</div>
                <div class="mt-1 font-mono text-xl font-extrabold text-emerald-700 dark:text-emerald-400">{{ $summary['in_stock'] }}</div>
            </a>
            <a href="{{ route('admin.tally_sync.stock.index', ['stock_filter' => 'out_of_stock']) }}" class="box-shadow min-w-0 rounded-xl bg-white p-3.5 transition-shadow hover:shadow-md dark:bg-gray-900">
                <div class="truncate text-[11px] font-bold uppercase text-amber-600">@tallyLang('tally_sync::app.stock.out-of-stock')</div>
                <div class="mt-1 font-mono text-xl font-extrabold text-amber-700 dark:text-amber-400">{{ $summary['out_of_stock'] }}</div>
            </a>
            <a href="{{ route('admin.tally_sync.stock.index', ['stock_filter' => 'negative_stock']) }}" class="box-shadow min-w-0 rounded-xl bg-white p-3.5 transition-shadow hover:shadow-md dark:bg-gray-900">
                <div class="truncate text-[11px] font-bold uppercase text-rose-600">@tallyLang('tally_sync::app.stock.negative-alert')</div>
                <div class="mt-1 font-mono text-xl font-extrabold text-rose-700 dark:text-rose-400">{{ $summary['negative_stock'] }}</div>
            </a>
        </div>

        <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
            <div class="flex flex-wrap items-center gap-1.5">
                @foreach ([
                    'items' => 'tally_sync::app.stock.tab-items',
                    'groups' => 'tally_sync::app.stock.tab-groups',
                    'categories' => 'tally_sync::app.stock.tab-categories',
                    'godowns' => 'tally_sync::app.stock.tab-godowns',
                    'batches' => 'tally_sync::app.stock.tab-batches',
                    'reorder' => 'tally_sync::app.stock.tab-reorder',
                ] as $tabKey => $tabLabel)
                    <a
                        href="{{ route('admin.tally_sync.stock.index', ['tab' => $tabKey]) }}"
                        class="inline-flex min-h-[44px] items-center rounded-full border px-3.5 text-xs font-semibold md:min-h-[38px] {{ $tab === $tabKey ? 'border-blue-600 bg-blue-600 text-white' : 'border-gray-300 bg-white text-gray-700 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200' }}"
                    >
                        @tallyLang($tabLabel)
                    </a>
                @endforeach
            </div>

            @if (bouncer()->hasPermission('tally_sync.stock.mapping'))
                <a
                    href="{{ route('admin.tally_sync.stock.mapping.index') }}"
                    class="primary-button inline-flex min-h-[44px] items-center text-xs! md:min-h-[38px]"
                >
                    @tallyLang('tally_sync::app.stock.mapping-tab') &rarr;
                </a>
            @endif
        </div>

        <div class="box-shadow rounded-xl bg-white p-4 dark:bg-gray-900">
            @if ($tab === 'items')
                <x-admin::datagrid
                    :src="route('admin.tally_sync.stock.index', array_filter(['stock_filter' => $stockFilter]))"
                />
            @elseif ($tab === 'groups')
                <div class="max-w-full overflow-x-auto">
                    <table class="w-full border-collapse text-left text-xs">
                        <thead>
                            <tr class="border-b border-gray-200 text-gray-500 dark:border-gray-800">
                                <th class="py-2.5 pr-3">@tallyLang('tally_sync::app.stock.col-group')</th>
                                <th class="py-2.5 pr-3 text-right">Items</th>
                                <th class="py-2.5 pr-3 text-right">Total Qty</th>
                                <th class="py-2.5 text-right">@tallyLang('tally_sync::app.stock.col-value')</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                            @forelse ($groups as $row)
                                <tr>
                                    <td class="py-2.5 pr-3 font-semibold">{{ $row->group_name }}</td>
                                    <td class="py-2.5 pr-3 text-right font-mono">{{ $row->item_count }}</td>
                                    <td class="py-2.5 pr-3 text-right font-mono">{{ rtrim(rtrim((string) $row->total_qty, '0'), '.') ?: '0' }}</td>
                                    <td class="py-2.5 text-right font-mono font-bold">
                                        {{ $row->total_value === null ? tally_t('tally_sync::app.common.restricted') : \OpenTally\BagistoTallySync\Support\PaiseFormatter::formatInrDecimal((string) $row->total_value) }}
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="4" class="py-6 text-center text-gray-400">—</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            @elseif ($tab === 'categories')
                <div class="max-w-full overflow-x-auto">
                    <table class="w-full border-collapse text-left text-xs">
                        <thead>
                            <tr class="border-b border-gray-200 text-gray-500 dark:border-gray-800">
                                <th class="py-2.5 pr-3">Category</th>
                                <th class="py-2.5 pr-3 text-right">Items</th>
                                <th class="py-2.5 pr-3 text-right">Total Qty</th>
                                <th class="py-2.5 text-right">@tallyLang('tally_sync::app.stock.col-value')</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                            @forelse ($categories as $row)
                                <tr>
                                    <td class="py-2.5 pr-3 font-semibold">{{ $row->category_name }}</td>
                                    <td class="py-2.5 pr-3 text-right font-mono">{{ $row->item_count }}</td>
                                    <td class="py-2.5 pr-3 text-right font-mono">{{ rtrim(rtrim((string) ($row->total_qty ?? '0'), '0'), '.') ?: '0' }}</td>
                                    <td class="py-2.5 text-right font-mono font-bold">
                                        {{ $row->total_value === null ? tally_t('tally_sync::app.common.restricted') : \OpenTally\BagistoTallySync\Support\PaiseFormatter::formatInrDecimal((string) $row->total_value) }}
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="4" class="py-6 text-center text-gray-400">—</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            @elseif ($tab === 'godowns')
                @php
                    $godownTotalItems = (int) $godowns->sum(static fn ($g): int => (int) ($g->item_count ?? 0));
                    $godownTotalQty = (float) $godowns->sum(static fn ($g): float => (float) ($g->total_qty ?? 0));
                    $godownTotalValuePaise = (int) $godowns->sum(static fn ($g): int => (int) ($g->total_value_paise ?? 0));
                @endphp
                <div class="max-w-full overflow-x-auto">
                    <table class="w-full border-collapse text-left text-xs">
                        <thead>
                            <tr class="border-b border-gray-200 text-gray-500 dark:border-gray-800">
                                <th class="py-2.5 pr-3">Godown</th>
                                <th class="py-2.5 pr-3">Parent</th>
                                <th class="py-2.5 pr-3 text-right">Items</th>
                                <th class="py-2.5 pr-3 text-right">Total Qty</th>
                                <th class="py-2.5 pr-3 text-right">@tallyLang('tally_sync::app.stock.col-value')</th>
                                <th class="py-2.5 text-right">Catalog Sync</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                            @forelse ($godowns as $godown)
                                <tr>
                                    <td class="py-2.5 pr-3 font-semibold">{{ $godown->name }}</td>
                                    <td class="py-2.5 pr-3 text-gray-500">{{ $godown->parent_name ?: 'Primary' }}</td>
                                    <td class="py-2.5 pr-3 text-right font-mono">{{ (int) ($godown->item_count ?? 0) }}</td>
                                    <td class="py-2.5 pr-3 text-right font-mono">{{ rtrim(rtrim((string) ($godown->total_qty ?? '0'), '0'), '.') ?: '0' }}</td>
                                    <td class="py-2.5 pr-3 text-right font-mono font-bold">
                                        {{ $godown->total_value_formatted ?? ($canViewPurchaseCost ? '₹0.00' : tally_t('tally_sync::app.common.restricted')) }}
                                    </td>
                                    <td class="py-2.5 text-right">
                                        <span class="{{ $godown->sync_to_bagisto ? 'label-active' : 'label-pending' }}">
                                            {{ $godown->sync_to_bagisto ? 'YES' : 'NO' }}
                                        </span>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="6" class="py-6 text-center text-gray-400">—</td></tr>
                            @endforelse
                        </tbody>
                        @if ($godowns->isNotEmpty())
                            <tfoot>
                                <tr class="border-t-2 border-gray-300 bg-gray-50 font-bold dark:border-gray-700 dark:bg-gray-800">
                                    <td colspan="2" class="py-2.5 pr-3">Total ({{ $godowns->count() }} Godowns)</td>
                                    <td class="py-2.5 pr-3 text-right font-mono">{{ $godownTotalItems }}</td>
                                    <td class="py-2.5 pr-3 text-right font-mono">{{ rtrim(rtrim(number_format($godownTotalQty, 4, '.', ''), '0'), '.') ?: '0' }}</td>
                                    <td class="py-2.5 pr-3 text-right font-mono text-blue-700 dark:text-blue-400">
                                        {{ $canViewPurchaseCost ? \OpenTally\BagistoTallySync\Support\PaiseFormatter::formatInr($godownTotalValuePaise) : tally_t('tally_sync::app.common.restricted') }}
                                    </td>
                                    <td class="py-2.5"></td>
                                </tr>
                            </tfoot>
                        @endif
                    </table>
                </div>
            @elseif ($tab === 'reorder')
                <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                    <h2 class="text-sm font-bold text-gray-900 dark:text-white">
                        @tallyLang('tally_sync::app.stock.tab-reorder') ({{ $reorderItems->count() }})
                    </h2>
                    @if (bouncer()->hasPermission('tally_sync.vouchers.create'))
                        <a
                            href="{{ route('admin.tally_sync.vouchers.create', ['entity_type' => 'purchase_order']) }}"
                            class="primary-button inline-flex min-h-[44px] items-center text-xs! md:min-h-[38px]"
                        >
                            + @tallyLang('tally_sync::app.stock.create-po')
                        </a>
                    @endif
                </div>
                <div class="max-w-full overflow-x-auto">
                    <table class="w-full border-collapse text-left text-xs">
                        <thead>
                            <tr class="border-b border-gray-200 text-gray-500 dark:border-gray-800">
                                <th class="py-2.5 pr-3">@tallyLang('tally_sync::app.stock.col-name')</th>
                                <th class="py-2.5 pr-3 text-right">Closing Qty</th>
                                <th class="py-2.5 pr-3 text-right">Reorder Level</th>
                                <th class="py-2.5 pr-3 text-right">Min Order Qty</th>
                                <th class="py-2.5 text-right">@tallyLang('tally_sync::app.common.actions')</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                            @forelse ($reorderItems as $item)
                                <tr>
                                    <td class="py-2.5 pr-3 font-semibold">{{ $item->name }}</td>
                                    <td class="py-2.5 pr-3 text-right font-mono font-bold text-rose-600">{{ rtrim(rtrim((string) $item->closing_qty, '0'), '.') ?: '0' }}</td>
                                    <td class="py-2.5 pr-3 text-right font-mono">{{ rtrim(rtrim((string) $item->reorder_level, '0'), '.') ?: '0' }}</td>
                                    <td class="py-2.5 pr-3 text-right font-mono">{{ $item->min_order_qty !== null ? (rtrim(rtrim((string) $item->min_order_qty, '0'), '.') ?: '0') : '—' }}</td>
                                    <td class="py-2.5 text-right">
                                        @if (bouncer()->hasPermission('tally_sync.vouchers.create'))
                                            <a
                                                href="{{ route('admin.tally_sync.vouchers.create', ['entity_type' => 'purchase_order']) }}"
                                                class="secondary-button inline-flex min-h-[44px] items-center text-xs! md:min-h-[34px]"
                                            >
                                                + PO
                                            </a>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="py-6 text-center text-gray-400">—</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            @else
                @if ($batchSnapshot && ! empty($batchStructured['sections']))
                    <div class="mb-3 flex flex-wrap items-center justify-between gap-2 text-xs text-gray-500">
                        <span class="font-mono">Snapshot: {{ $batchSnapshot['fetched_at'] ?? '' }}</span>
                        <a
                            href="{{ route('admin.tally_sync.reports.show', 'batch_summary') }}"
                            class="secondary-button inline-flex min-h-[44px] items-center text-xs! md:min-h-[36px]"
                        >
                            @tallyLang('tally_sync::app.reports.batch-summary') &rarr;
                        </a>
                    </div>
                    @foreach ($batchStructured['sections'] as $section)
                        <div class="max-w-full overflow-x-auto">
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
                                    @forelse (($section['rows'] ?? []) as $row)
                                        <tr>
                                            @foreach (($row['cells'] ?? []) as $idx => $cell)
                                                <td class="px-3 py-2.5 {{ ($section['columns'][$idx]['align'] ?? 'left') === 'right' ? 'text-right font-mono' : 'text-left' }} {{ $idx === 0 ? 'font-semibold' : '' }}">
                                                    {{ $cell }}
                                                </td>
                                            @endforeach
                                        </tr>
                                    @empty
                                        <tr><td colspan="{{ max(1, count($section['columns'] ?? [])) }}" class="py-6 text-center text-gray-400">—</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    @endforeach
                @else
                    <p class="py-4 text-center text-xs text-gray-500">@tallyLang('tally_sync::app.reports.snapshot-empty')</p>
                @endif
            @endif
        </div>
    @endif
</x-admin::layouts>
