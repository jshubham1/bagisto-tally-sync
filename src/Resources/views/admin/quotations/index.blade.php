<x-admin::layouts>
    <x-slot:title>
        @tallyLang('tally_sync::app.vouchers.quotations-tab')
    </x-slot>

    @include('tally_sync::admin.partials.header', [
        'pageTitle' => tally_t('tally_sync::app.vouchers.quotations-tab'),
        'pageSubtitle' => tally_t('tally_sync::app.vouchers.quotation'),
    ])

    @if (! $activeCompany)
        @include('tally_sync::admin.partials.empty-company')
    @else
        <div class="mb-5 grid grid-cols-1 gap-4 lg:grid-cols-3">
            <form
                method="POST"
                action="{{ route('admin.tally_sync.quotations.store') }}"
                class="box-shadow rounded-xl bg-white p-4 dark:bg-gray-900"
            >
                @csrf
                <input type="hidden" name="company_id" value="{{ $activeCompany->id }}" />

                <h2 class="mb-3 text-sm font-bold text-gray-900 dark:text-white">
                    @tallyLang('tally_sync::app.vouchers.quotation')
                </h2>

                <div class="space-y-2.5 text-xs">
                    <div>
                        <label class="mb-1 block font-bold">Party Name</label>
                        <input
                            type="text"
                            name="party_name"
                            required
                            class="min-h-[38px] w-full rounded-lg border border-gray-300 bg-white px-3 dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100"
                        />
                    </div>
                    <div class="grid grid-cols-2 gap-2">
                        <div>
                            <label class="mb-1 block font-bold">Date</label>
                            <input
                                type="date"
                                name="quote_date"
                                value="{{ $defaultDate }}"
                                class="min-h-[38px] w-full rounded-lg border border-gray-300 bg-white px-3 dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100"
                            />
                        </div>
                        <div>
                            <label class="mb-1 block font-bold">Party GSTIN</label>
                            <input
                                type="text"
                                name="party_gstin"
                                class="min-h-[38px] w-full rounded-lg border border-gray-300 bg-white px-3 font-mono uppercase dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100"
                            />
                        </div>
                    </div>

                    <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-800">
                        <div class="mb-2 font-bold text-gray-600 dark:text-gray-300">Line Item #1</div>
                        <input
                            type="text"
                            name="items[0][stock_item_name]"
                            required
                            placeholder="Item description"
                            class="mb-2 min-h-[36px] w-full rounded border border-gray-300 bg-white px-2.5 dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100"
                        />
                        <div class="grid grid-cols-3 gap-2">
                            <input type="number" step="0.01" min="0.01" name="items[0][qty]" value="1" required placeholder="Qty" class="min-h-[36px] rounded border border-gray-300 bg-white px-2 dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100" />
                            <input type="number" step="0.01" min="0" name="items[0][rate]" value="0" required placeholder="Rate" class="min-h-[36px] rounded border border-gray-300 bg-white px-2 dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100" />
                            <input type="number" step="0.01" min="0" max="100" name="items[0][gst_rate]" value="18" placeholder="GST %" class="min-h-[36px] rounded border border-gray-300 bg-white px-2 dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100" />
                        </div>
                    </div>

                    <button type="submit" class="primary-button min-h-[40px] w-full text-xs!">
                        @tallyLang('tally_sync::app.common.save')
                    </button>
                </div>
            </form>

            <div class="box-shadow rounded-xl bg-white p-4 dark:bg-gray-900 lg:col-span-2">
                <h2 class="mb-3 text-sm font-bold text-gray-900 dark:text-white">
                    Recent Quotations (1-Click Convert)
                </h2>
                <div class="max-w-full overflow-x-auto">
                    <table class="w-full border-collapse text-left text-xs">
                        <thead>
                            <tr class="border-b border-gray-200 text-gray-500 dark:border-gray-800">
                                <th class="py-2 pr-3">Quote #</th>
                                <th class="py-2 pr-3">Party</th>
                                <th class="py-2 pr-3 text-right">Total</th>
                                <th class="py-2 pr-3">Status</th>
                                <th class="py-2 text-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                            @forelse ($quotations as $quote)
                                <tr>
                                    <td class="py-2.5 pr-3 font-mono font-bold">{{ $quote->quote_number }}</td>
                                    <td class="py-2.5 pr-3">{{ $quote->party_name }}</td>
                                    <td class="py-2.5 pr-3 text-right font-mono font-bold">{{ \OpenTally\BagistoTallySync\Support\PaiseFormatter::formatInrDecimal((string) $quote->total_amount) }}</td>
                                    <td class="py-2.5 pr-3">{{ strtoupper((string) $quote->status) }}</td>
                                    <td class="py-2.5 text-right">
                                        @if (! in_array($quote->status, ['converted_so', 'converted_inv', 'cancelled'], true))
                                            <div class="inline-flex flex-wrap justify-end gap-1.5">
                                                <form method="POST" action="{{ route('admin.tally_sync.quotations.convert', $quote->id) }}">
                                                    @csrf
                                                    <input type="hidden" name="target" value="sales_order" />
                                                    <button type="submit" class="secondary-button min-h-[32px] text-[11px]!">
                                                        @tallyLang('tally_sync::app.vouchers.convert-so')
                                                    </button>
                                                </form>
                                                <form method="POST" action="{{ route('admin.tally_sync.quotations.convert', $quote->id) }}">
                                                    @csrf
                                                    <input type="hidden" name="target" value="sales" />
                                                    <button type="submit" class="primary-button min-h-[32px] text-[11px]!">
                                                        @tallyLang('tally_sync::app.vouchers.convert-invoice')
                                                    </button>
                                                </form>
                                            </div>
                                        @else
                                            <span class="text-gray-400">—</span>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="5" class="py-6 text-center text-gray-400">—</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="box-shadow rounded-xl bg-white p-4 dark:bg-gray-900">
            <x-admin::datagrid :src="route('admin.tally_sync.quotations.index')" />
        </div>
    @endif
</x-admin::layouts>
