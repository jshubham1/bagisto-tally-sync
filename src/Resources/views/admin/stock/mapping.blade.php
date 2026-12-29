<x-admin::layouts>
    <x-slot:title>
        @tallyLang('tally_sync::app.stock.mapping-tab')
    </x-slot>

    @include('tally_sync::admin.partials.header', [
        'pageTitle' => tally_t('tally_sync::app.stock.mapping-tab'),
        'pageSubtitle' => tally_t('tally_sync::app.stock.opt-in-notice'),
    ])

    @if (! $activeCompany)
        @include('tally_sync::admin.partials.empty-company')
    @else
        <div class="mb-5 grid grid-cols-1 gap-4 lg:grid-cols-2">
            <form
                method="POST"
                action="{{ route('admin.tally_sync.stock.mapping.sync') }}"
                class="box-shadow min-w-0 rounded-xl bg-white p-4 dark:bg-gray-900"
            >
                @csrf
                <input type="hidden" name="company_id" value="{{ $activeCompany->id }}" />

                <h2 class="mb-3 text-sm font-bold text-gray-900 dark:text-white">
                    Global Opt-In Catalog Sync Controls
                </h2>

                <div class="space-y-3 text-xs">
                    <label class="flex min-h-[44px] cursor-pointer items-center gap-2.5 font-semibold md:min-h-[34px]">
                        <input type="hidden" name="auto_sync_stock" value="0" />
                        <input type="checkbox" name="auto_sync_stock" value="1" class="h-5 w-5 rounded border-gray-300" @checked($activeCompany->auto_sync_stock) />
                        <span>Enable Opt-In Stock Qty Sync to Bagisto</span>
                    </label>

                    <label class="flex min-h-[44px] cursor-pointer items-center gap-2.5 font-semibold md:min-h-[34px]">
                        <input type="hidden" name="auto_sync_hsn_gst" value="0" />
                        <input type="checkbox" name="auto_sync_hsn_gst" value="1" class="h-5 w-5 rounded border-gray-300" @checked($activeCompany->auto_sync_hsn_gst) />
                        <span>Fill-If-Empty HSN Code &amp; GST Rate</span>
                    </label>
                </div>

                <div class="mt-4 flex flex-wrap items-center gap-2">
                    <button type="submit" name="dry_run" value="1" class="secondary-button min-h-[44px] text-xs! md:min-h-[38px]">
                        @tallyLang('tally_sync::app.stock.dry-run-preview')
                    </button>
                    <button type="submit" name="dry_run" value="0" class="primary-button min-h-[44px] text-xs! md:min-h-[38px]">
                        @tallyLang('tally_sync::app.stock.apply-sync')
                    </button>
                </div>
            </form>

            <form
                method="POST"
                action="{{ route('admin.tally_sync.stock.mapping.store') }}"
                class="box-shadow min-w-0 rounded-xl bg-white p-4 dark:bg-gray-900"
            >
                @csrf
                <input type="hidden" name="company_id" value="{{ $activeCompany->id }}" />

                <h2 class="mb-3 text-sm font-bold text-gray-900 dark:text-white">
                    Link Tally Item &rarr; Leaf Simple Bagisto SKU
                </h2>

                <div class="grid grid-cols-1 gap-3 text-xs sm:grid-cols-2">
                    <select
                        name="tally_stock_item_id"
                        required
                        class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-2.5 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                    >
                        <option value="">Select Tally Stock Item</option>
                        @foreach ($stockItems as $item)
                            <option value="{{ $item->id }}">{{ $item->name }} ({{ $item->closing_qty }})</option>
                        @endforeach
                    </select>

                    <select
                        name="product_id"
                        required
                        class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-2.5 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                    >
                        <option value="">Select Leaf Simple SKU</option>
                        @foreach ($simpleProducts as $product)
                            <option value="{{ $product->id }}">{{ $product->sku }} (#{{ $product->id }})</option>
                        @endforeach
                    </select>

                    <input
                        type="number"
                        step="0.0001"
                        min="0.0001"
                        name="qty_multiplier"
                        value="1"
                        placeholder="Qty Multiplier"
                        class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-2.5 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                    />

                    <div class="flex flex-wrap items-center gap-3">
                        <label class="inline-flex min-h-[44px] cursor-pointer items-center gap-2 font-semibold md:min-h-[34px]">
                            <input type="checkbox" name="sync_stock_enabled" value="1" class="h-5 w-5 rounded border-gray-300" />
                            <span>Sync Stock</span>
                        </label>
                        <label class="inline-flex min-h-[44px] cursor-pointer items-center gap-2 font-semibold md:min-h-[34px]">
                            <input type="checkbox" name="sync_hsn_gst_enabled" value="1" class="h-5 w-5 rounded border-gray-300" />
                            <span>Sync HSN/GST</span>
                        </label>
                    </div>
                </div>

                <div class="mt-3 flex justify-end">
                    <button type="submit" class="primary-button min-h-[44px] w-full text-xs! sm:w-auto md:min-h-[38px]">
                        @tallyLang('tally_sync::app.common.save')
                    </button>
                </div>
            </form>
        </div>

        @if (is_array($dryRunPreview))
            <div class="box-shadow mb-5 rounded-xl border border-blue-200 bg-blue-50/40 p-4 dark:border-blue-900 dark:bg-blue-950/30">
                <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                    <h3 class="text-xs font-bold uppercase text-blue-900 dark:text-blue-200">Dry-Run Preview Result</h3>
                    <div class="flex flex-wrap items-center gap-2 text-[11px]">
                        <span class="rounded bg-white px-2.5 py-1 font-bold text-gray-800 dark:bg-gray-900 dark:text-gray-200">
                            Affected Products: {{ count((array) ($dryRunPreview['affected_product_ids'] ?? [])) }}
                        </span>
                        <span class="rounded bg-white px-2.5 py-1 font-bold text-gray-800 dark:bg-gray-900 dark:text-gray-200">
                            Attributes: {{ implode(', ', (array) ($dryRunPreview['changed_attributes'] ?? [])) ?: 'None' }}
                        </span>
                    </div>
                </div>

                @if (empty($dryRunPreview['changes']))
                    <p class="rounded-lg bg-white p-4 text-center text-xs text-gray-500 dark:bg-gray-950">
                        @tallyLang('tally_sync::app.stock.dry-run-no-changes')
                    </p>
                @else
                    <div class="max-w-full overflow-x-auto rounded-lg bg-white dark:bg-gray-950">
                        <table class="w-full border-collapse text-left text-xs">
                            <thead>
                                <tr class="border-b border-gray-200 bg-gray-50 text-gray-600 dark:border-gray-800 dark:bg-gray-900 dark:text-gray-300">
                                    <th class="px-3 py-2">Product #</th>
                                    <th class="px-3 py-2">Dimension</th>
                                    <th class="px-3 py-2 text-right">Current</th>
                                    <th class="px-3 py-2 text-right">Proposed</th>
                                    <th class="px-3 py-2 text-right">Change</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                                @foreach ($dryRunPreview['changes'] as $change)
                                    <tr>
                                        <td class="px-3 py-2 font-mono font-bold">#{{ $change['product_id'] ?? '' }}</td>
                                        <td class="px-3 py-2 uppercase">{{ $change['dimension'] ?? '' }}</td>
                                        <td class="px-3 py-2 text-right font-mono">{{ $change['current_qty'] ?? ($change['current_value'] ?? '—') }}</td>
                                        <td class="px-3 py-2 text-right font-mono font-bold">{{ $change['proposed_qty'] ?? ($change['proposed_value'] ?? '—') }}</td>
                                        <td class="px-3 py-2 text-right">
                                            <span class="{{ ! empty($change['will_change']) ? 'label-active' : 'label-pending' }}">
                                                {{ ! empty($change['will_change']) ? 'YES' : 'NO' }}
                                            </span>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        @endif

        @if ($suggestions !== [])
            <div class="box-shadow mb-5 rounded-xl bg-white p-4 dark:bg-gray-900">
                <h2 class="mb-3 text-sm font-bold text-gray-900 dark:text-white">
                    @tallyLang('tally_sync::app.stock.auto-suggestions') ({{ count($suggestions) }})
                </h2>
                <div class="space-y-2 text-xs">
                    @foreach ($suggestions as $sug)
                        <div class="flex flex-col gap-2 rounded-lg border border-gray-200 p-3 dark:border-gray-800 sm:flex-row sm:items-center sm:justify-between">
                            <div class="w-full min-w-0 sm:w-auto sm:flex-1">
                                <span class="font-bold">{{ $sug['tally_name'] }}</span>
                                <span class="mx-2 text-gray-400">&rarr;</span>
                                <span class="font-mono font-bold text-blue-700 dark:text-blue-400">{{ $sug['bagisto_sku'] }}</span>
                                <span class="ml-2 rounded bg-gray-100 px-1.5 py-0.5 text-[10px] uppercase dark:bg-gray-800">{{ $sug['match_method'] }}</span>
                            </div>
                            <form method="POST" action="{{ route('admin.tally_sync.stock.mapping.store') }}">
                                @csrf
                                <input type="hidden" name="company_id" value="{{ $activeCompany->id }}" />
                                <input type="hidden" name="tally_stock_item_id" value="{{ $sug['tally_stock_item_id'] }}" />
                                <input type="hidden" name="product_id" value="{{ $sug['product_id'] }}" />
                                <input type="hidden" name="match_method" value="{{ $sug['match_method'] }}" />
                                <button type="submit" class="secondary-button min-h-[44px] text-xs! md:min-h-[36px]">
                                    Link (Opt-In Off)
                                </button>
                            </form>
                        </div>
                    @endforeach
                </div>
            </div>
        @endif

        <div class="box-shadow mb-5 rounded-xl bg-white p-4 dark:bg-gray-900">
            <h2 class="mb-3 text-sm font-bold text-gray-900 dark:text-white">Active SKU Mappings ({{ $mappings->count() }})</h2>
            <div class="max-w-full overflow-x-auto">
                <table class="w-full border-collapse text-left text-xs">
                    <thead>
                        <tr class="border-b border-gray-200 text-gray-500 dark:border-gray-800">
                            <th class="py-2 pr-3">Tally Item</th>
                            <th class="py-2 pr-3">Bagisto SKU</th>
                            <th class="py-2 pr-3">Multiplier</th>
                            <th class="py-2 pr-3">Stock / HSN / Price</th>
                            <th class="py-2 text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                        @forelse ($mappings as $map)
                            <tr>
                                <td class="py-2 pr-3 font-semibold">{{ $map->stockItem?->name ?? '#'.$map->tally_stock_item_id }}</td>
                                <td class="py-2 pr-3 font-mono font-bold">{{ $map->bagisto_sku }}</td>
                                <td class="py-2 pr-3 font-mono">{{ $map->qty_multiplier }}</td>
                                <td class="py-2 pr-3 font-mono">
                                    {{ $map->sync_stock_enabled ? 'STK:ON' : 'STK:OFF' }} &middot;
                                    {{ $map->sync_hsn_gst_enabled ? 'HSN:ON' : 'HSN:OFF' }} &middot;
                                    {{ $map->sync_price_enabled ? 'PRC:ON' : 'PRC:OFF' }}
                                </td>
                                <td class="py-2 text-right">
                                    <form method="POST" action="{{ route('admin.tally_sync.stock.mapping.destroy', $map->id) }}" class="inline">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="inline-flex min-h-[44px] cursor-pointer items-center rounded-lg bg-rose-50 px-3 text-xs font-bold text-rose-700 hover:bg-rose-100 md:min-h-[34px]">
                                            Unmap
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="py-6 text-center text-gray-400">—</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        @if ($isSuperAdmin)
            <form
                method="POST"
                action="{{ route('admin.tally_sync.stock.price_override') }}"
                class="box-shadow rounded-xl border border-amber-300 bg-amber-50/40 p-4 dark:border-amber-900 dark:bg-amber-950/30"
            >
                @csrf
                <input type="hidden" name="company_id" value="{{ $activeCompany->id }}" />
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <label class="inline-flex min-h-[44px] cursor-pointer items-center gap-2.5 text-xs font-bold text-amber-900 dark:text-amber-200 md:min-h-[36px]">
                        <input type="hidden" name="auto_sync_price" value="0" />
                        <input type="checkbox" name="auto_sync_price" value="1" class="h-5 w-5 rounded border-amber-400" @checked($activeCompany->auto_sync_price) />
                        <span>@tallyLang('tally_sync::app.common.super-admin-only'): Allow Tally Standard Price Sync to Storefront</span>
                    </label>
                    <button type="submit" class="secondary-button min-h-[44px] w-full text-xs! sm:w-auto md:min-h-[38px]">
                        @tallyLang('tally_sync::app.common.save')
                    </button>
                </div>
            </form>
        @endif
    @endif
</x-admin::layouts>
