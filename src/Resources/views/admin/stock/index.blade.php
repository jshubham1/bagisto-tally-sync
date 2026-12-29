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
            <a href="{{ route('admin.tally_sync.stock.index') }}" class="box-shadow rounded-xl bg-white p-3.5 dark:bg-gray-900">
                <div class="text-[11px] font-bold uppercase text-gray-500">@tallyLang('tally_sync::app.stock.tab-items')</div>
                <div class="mt-1 font-mono text-xl font-extrabold">{{ $summary['total'] }}</div>
            </a>
            <a href="{{ route('admin.tally_sync.stock.index', ['stock_filter' => 'in_stock']) }}" class="box-shadow rounded-xl bg-white p-3.5 dark:bg-gray-900">
                <div class="text-[11px] font-bold uppercase text-emerald-600">@tallyLang('tally_sync::app.stock.in-stock')</div>
                <div class="mt-1 font-mono text-xl font-extrabold text-emerald-700 dark:text-emerald-400">{{ $summary['in_stock'] }}</div>
            </a>
            <a href="{{ route('admin.tally_sync.stock.index', ['stock_filter' => 'out_of_stock']) }}" class="box-shadow rounded-xl bg-white p-3.5 dark:bg-gray-900">
                <div class="text-[11px] font-bold uppercase text-amber-600">@tallyLang('tally_sync::app.stock.out-of-stock')</div>
                <div class="mt-1 font-mono text-xl font-extrabold text-amber-700 dark:text-amber-400">{{ $summary['out_of_stock'] }}</div>
            </a>
            <a href="{{ route('admin.tally_sync.stock.index', ['stock_filter' => 'negative_stock']) }}" class="box-shadow rounded-xl bg-white p-3.5 dark:bg-gray-900">
                <div class="text-[11px] font-bold uppercase text-rose-600">@tallyLang('tally_sync::app.stock.negative-alert')</div>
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
                        class="inline-flex min-h-[38px] items-center rounded-full border px-3 text-xs font-semibold {{ $tab === $tabKey ? 'border-blue-600 bg-blue-600 text-white' : 'border-gray-300 bg-white text-gray-700 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200' }}"
                    >
                        @tallyLang($tabLabel)
                    </a>
                @endforeach
            </div>

            @if (bouncer()->hasPermission('tally_sync.stock.mapping'))
                <a
                    href="{{ route('admin.tally_sync.stock.mapping.index') }}"
                    class="primary-button min-h-[40px] text-xs!"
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
                                <th class="py-2 pr-3">@tallyLang('tally_sync::app.stock.col-group')</th>
                                <th class="py-2 pr-3 text-right">Items</th>
                                <th class="py-2 pr-3 text-right">Total Qty</th>
                                <th class="py-2 text-right">@tallyLang('tally_sync::app.stock.col-value')</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                            @forelse ($groups as $row)
                                <tr>
                                    <td class="py-2 pr-3 font-semibold">{{ $row->group_name }}</td>
                                    <td class="py-2 pr-3 text-right font-mono">{{ $row->item_count }}</td>
                                    <td class="py-2 pr-3 text-right font-mono">{{ rtrim(rtrim((string) $row->total_qty, '0'), '.') }}</td>
                                    <td class="py-2 text-right font-mono font-bold">{{ \OpenTally\BagistoTallySync\Support\PaiseFormatter::formatInrDecimal((string) $row->total_value) }}</td>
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
                                <th class="py-2 pr-3">Category</th>
                                <th class="py-2 pr-3 text-right">Items</th>
                                <th class="py-2 text-right">@tallyLang('tally_sync::app.stock.col-value')</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                            @forelse ($categories as $row)
                                <tr>
                                    <td class="py-2 pr-3 font-semibold">{{ $row->category_name }}</td>
                                    <td class="py-2 pr-3 text-right font-mono">{{ $row->item_count }}</td>
                                    <td class="py-2 text-right font-mono font-bold">{{ \OpenTally\BagistoTallySync\Support\PaiseFormatter::formatInrDecimal((string) $row->total_value) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="3" class="py-6 text-center text-gray-400">—</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            @elseif ($tab === 'godowns')
                <div class="max-w-full overflow-x-auto">
                    <table class="w-full border-collapse text-left text-xs">
                        <thead>
                            <tr class="border-b border-gray-200 text-gray-500 dark:border-gray-800">
                                <th class="py-2 pr-3">Godown</th>
                                <th class="py-2 pr-3">Parent</th>
                                <th class="py-2 text-right">Catalog Sync Enabled</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                            @forelse ($godowns as $godown)
                                <tr>
                                    <td class="py-2 pr-3 font-semibold">{{ $godown->name }}</td>
                                    <td class="py-2 pr-3 text-gray-500">{{ $godown->parent_name ?: 'Primary' }}</td>
                                    <td class="py-2 text-right">{{ $godown->sync_to_bagisto ? 'YES' : 'NO' }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="3" class="py-6 text-center text-gray-400">—</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            @elseif ($tab === 'reorder')
                <div class="max-w-full overflow-x-auto">
                    <table class="w-full border-collapse text-left text-xs">
                        <thead>
                            <tr class="border-b border-gray-200 text-gray-500 dark:border-gray-800">
                                <th class="py-2 pr-3">@tallyLang('tally_sync::app.stock.col-name')</th>
                                <th class="py-2 pr-3 text-right">Closing Qty</th>
                                <th class="py-2 pr-3 text-right">Reorder Level</th>
                                <th class="py-2 text-right">Min Order Qty</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                            @forelse ($reorderItems as $item)
                                <tr>
                                    <td class="py-2 pr-3 font-semibold">{{ $item->name }}</td>
                                    <td class="py-2 pr-3 text-right font-mono text-rose-600">{{ $item->closing_qty }}</td>
                                    <td class="py-2 pr-3 text-right font-mono">{{ $item->reorder_level }}</td>
                                    <td class="py-2 text-right font-mono">{{ $item->min_order_qty ?? '—' }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="4" class="py-6 text-center text-gray-400">—</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            @else
                @if ($batchSnapshot)
                    <pre class="max-h-[480px] overflow-auto rounded-lg bg-gray-50 p-4 font-mono text-xs dark:bg-gray-950">{{ json_encode($batchSnapshot['payload'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
                @else
                    <p class="text-xs text-gray-500">@tallyLang('tally_sync::app.reports.snapshot-empty')</p>
                @endif
            @endif
        </div>
    @endif
</x-admin::layouts>
