<x-admin::layouts>
    <x-slot:title>
        @tallyLang('tally_sync::app.vouchers.quotations-tab')
    </x-slot>

    @include('tally_sync::admin.partials.header', [
        'pageTitle' => tally_t('tally_sync::app.vouchers.quotations-tab'),
        'pageSubtitle' => tally_t('tally_sync::app.vouchers.quotation'),
    ])

    @include('tally_sync::admin.partials.whatsapp-banner')

    @if (! $activeCompany)
        @include('tally_sync::admin.partials.empty-company')
    @else
        @php
            $editPayload = null;
            if (! empty($editingQuotation)) {
                $editPayload = [
                    'id' => (int) $editingQuotation->id,
                    'quote_number' => (string) $editingQuotation->quote_number,
                    'quote_date' => $editingQuotation->quote_date?->format('Y-m-d') ?? $defaultDate,
                    'valid_until' => $editingQuotation->valid_until?->format('Y-m-d') ?? '',
                    'party_ledger_guid' => (string) ($editingQuotation->party_ledger_guid ?? ''),
                    'party_name' => (string) $editingQuotation->party_name,
                    'party_mobile' => (string) ($editingQuotation->party_mobile ?? ''),
                    'party_gstin' => (string) ($editingQuotation->party_gstin ?? ''),
                    'terms_text' => (string) ($editingQuotation->terms_text ?? ''),
                    'items' => is_array($editingQuotation->items_json) ? $editingQuotation->items_json : [],
                ];
            }
        @endphp

        <div class="mb-5 grid grid-cols-1 gap-4 lg:grid-cols-12">
            <div class="box-shadow min-w-0 rounded-xl bg-white p-4 dark:bg-gray-900 lg:col-span-5">
                <v-opentally-quotation-form
                    :company-id="{{ (int) $activeCompany->id }}"
                    default-date="{{ $defaultDate }}"
                    store-url="{{ route('admin.tally_sync.quotations.store') }}"
                    update-url-template="{{ route('admin.tally_sync.quotations.update', ['id' => 999999]) }}"
                    index-url="{{ route('admin.tally_sync.quotations.index') }}"
                    csrf-token="{{ csrf_token() }}"
                    :ledgers='@json($ledgers ?? [])'
                    :stock-items='@json($stockItems ?? [])'
                    :editing-quotation='@json($editPayload)'
                ></v-opentally-quotation-form>
            </div>

            <div class="box-shadow min-w-0 rounded-xl bg-white p-4 dark:bg-gray-900 lg:col-span-7">
                <h2 class="mb-3 text-sm font-bold text-gray-900 dark:text-white">
                    Recent Quotations (Edit, PDF, WhatsApp &amp; 1-Click Convert)
                </h2>
                <div class="max-w-full overflow-x-auto">
                    <table class="w-full min-w-[680px] border-collapse text-left text-xs">
                        <thead>
                            <tr class="border-b border-gray-200 text-gray-500 dark:border-gray-800">
                                <th class="py-2 pr-3">Quote #</th>
                                <th class="py-2 pr-3">Party</th>
                                <th class="py-2 pr-3 text-right">Items</th>
                                <th class="py-2 pr-3 text-right">Total</th>
                                <th class="py-2 pr-3">Status</th>
                                <th class="py-2 text-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                            @forelse ($quotations as $quote)
                                @php
                                    $isMutable = ! in_array($quote->status, ['converted_so', 'converted_inv', 'cancelled'], true);
                                    $itemCount = is_array($quote->items_json) ? count($quote->items_json) : 0;
                                @endphp
                                <tr>
                                    <td class="py-2.5 pr-3 font-mono font-bold">
                                        {{ $quote->quote_number }}
                                        <div class="text-[10px] font-normal text-gray-500">{{ $quote->quote_date?->format('d M Y') }}</div>
                                    </td>
                                    <td class="py-2.5 pr-3 font-medium">
                                        {{ $quote->party_name }}
                                        @if ($quote->party_mobile)
                                            <div class="font-mono text-[10px] text-gray-500">{{ $quote->party_mobile }}</div>
                                        @endif
                                    </td>
                                    <td class="py-2.5 pr-3 text-right font-mono">{{ $itemCount }}</td>
                                    <td class="py-2.5 pr-3 text-right font-mono font-bold">{{ \OpenTally\BagistoTallySync\Support\PaiseFormatter::formatInrDecimal((string) $quote->total_amount) }}</td>
                                    <td class="py-2.5 pr-3">
                                        <span class="{{ $quote->status === 'cancelled' ? 'label-canceled' : ($isMutable ? 'label-pending' : 'label-active') }}">
                                            {{ strtoupper((string) $quote->status) }}
                                        </span>
                                    </td>
                                    <td class="py-2.5 text-right">
                                        <div class="inline-flex flex-wrap justify-end gap-1.5">
                                            <a
                                                href="{{ route('admin.tally_sync.quotations.pdf', ['id' => $quote->id, 'locale' => $uiLocale]) }}"
                                                target="_blank"
                                                class="secondary-button inline-flex min-h-[44px] items-center text-xs! md:min-h-[34px]"
                                            >
                                                @tallyLang('tally_sync::app.vouchers.download-quotation-pdf')
                                            </a>

                                            <form method="POST" action="{{ route('admin.tally_sync.quotations.share', $quote->id) }}">
                                                @csrf
                                                <input type="hidden" name="channel" value="whatsapp_wa_me" />
                                                <input type="hidden" name="locale" value="{{ $uiLocale }}" />
                                                <button
                                                    type="submit"
                                                    class="inline-flex min-h-[44px] cursor-pointer items-center rounded-lg bg-emerald-600 px-3 text-xs font-bold text-white hover:bg-emerald-700 md:min-h-[34px]"
                                                >
                                                    @tallyLang('tally_sync::app.vouchers.share-whatsapp')
                                                </button>
                                            </form>

                                            @if ($isMutable)
                                                <a
                                                    href="{{ route('admin.tally_sync.quotations.index', ['edit' => $quote->id]) }}"
                                                    class="secondary-button inline-flex min-h-[44px] items-center text-xs! md:min-h-[34px]"
                                                >
                                                    @tallyLang('tally_sync::app.common.edit')
                                                </a>

                                                <form method="POST" action="{{ route('admin.tally_sync.quotations.convert', $quote->id) }}">
                                                    @csrf
                                                    <input type="hidden" name="target" value="sales_order" />
                                                    <button type="submit" class="secondary-button min-h-[44px] text-xs! md:min-h-[34px]">
                                                        @tallyLang('tally_sync::app.vouchers.convert-so')
                                                    </button>
                                                </form>

                                                <form method="POST" action="{{ route('admin.tally_sync.quotations.convert', $quote->id) }}">
                                                    @csrf
                                                    <input type="hidden" name="target" value="sales" />
                                                    <button type="submit" class="primary-button min-h-[44px] text-xs! md:min-h-[34px]">
                                                        @tallyLang('tally_sync::app.vouchers.convert-invoice')
                                                    </button>
                                                </form>

                                                <form method="POST" action="{{ route('admin.tally_sync.quotations.cancel', $quote->id) }}">
                                                    @csrf
                                                    <button
                                                        type="submit"
                                                        class="inline-flex min-h-[44px] cursor-pointer items-center rounded-lg bg-rose-50 px-3 text-xs font-bold text-rose-700 hover:bg-rose-100 md:min-h-[34px]"
                                                    >
                                                        @tallyLang('tally_sync::app.common.cancel')
                                                    </button>
                                                </form>
                                            @endif
                                        </div>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="6" class="py-6 text-center text-gray-400">—</td>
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

    @pushOnce('scripts')
        <script
            type="text/x-template"
            id="v-opentally-quotation-form-template"
        >
            <form method="POST" :action="formAction" class="space-y-3 text-xs">
                <input type="hidden" name="_token" :value="csrfToken" />
                <input v-if="isEditing" type="hidden" name="_method" value="PUT" />
                <input type="hidden" name="company_id" :value="companyId" />
                <input type="hidden" name="party_ledger_guid" :value="partyLedgerGuid" />

                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="text-sm font-bold text-gray-900 dark:text-white">
                        @{{ isEditing ? 'Edit Quotation ' + editingQuotation.quote_number : 'Create Multi-Item Quotation' }}
                    </h2>
                    <a
                        v-if="isEditing"
                        :href="indexUrl"
                        class="secondary-button inline-flex min-h-[44px] items-center text-xs! md:min-h-[32px]"
                    >
                        Cancel Edit
                    </a>
                </div>

                <div>
                    <label class="mb-1 block font-bold text-gray-700 dark:text-gray-200">Pick Synced Customer (Optional)</label>
                    <select
                        v-model="partyLedgerGuid"
                        @change="applyLedgerSelection"
                        class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                    >
                        <option value="">Manual party entry</option>
                        <option v-for="l in ledgers" :key="l.tally_guid" :value="l.tally_guid">@{{ l.name }}</option>
                    </select>
                </div>

                <div>
                    <label class="mb-1 block font-bold text-gray-700 dark:text-gray-200">Party Name</label>
                    <input
                        type="text"
                        name="party_name"
                        v-model="partyName"
                        required
                        class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                    />
                </div>

                <div class="grid grid-cols-1 gap-2.5 sm:grid-cols-2">
                    <div class="min-w-0">
                        <label class="mb-1 block font-bold text-gray-700 dark:text-gray-200">Mobile (WhatsApp)</label>
                        <input
                            type="text"
                            name="party_mobile"
                            v-model="partyMobile"
                            placeholder="98XXXXXXXX"
                            class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                        />
                    </div>
                    <div class="min-w-0">
                        <label class="mb-1 block font-bold text-gray-700 dark:text-gray-200">Party GSTIN</label>
                        <input
                            type="text"
                            name="party_gstin"
                            v-model="partyGstin"
                            class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 font-mono text-base uppercase dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                        />
                    </div>
                    <div class="min-w-0">
                        <label class="mb-1 block font-bold text-gray-700 dark:text-gray-200">Quote Date</label>
                        <input
                            type="date"
                            name="quote_date"
                            v-model="quoteDate"
                            class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                        />
                    </div>
                    <div class="min-w-0">
                        <label class="mb-1 block font-bold text-gray-700 dark:text-gray-200">Valid Until</label>
                        <input
                            type="date"
                            name="valid_until"
                            v-model="validUntil"
                            class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                        />
                    </div>
                </div>

                <div class="space-y-2.5">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <span class="font-bold uppercase text-gray-600 dark:text-gray-300">Line Items (@{{ items.length }})</span>
                        <button
                            type="button"
                            @click="addItem"
                            class="secondary-button min-h-[44px] text-xs! md:min-h-[34px]"
                        >
                            @tallyLang('tally_sync::app.common.add-item')
                        </button>
                    </div>

                    <div
                        v-for="(item, idx) in items"
                        :key="'qitem-' + idx"
                        class="space-y-2 rounded-lg border border-gray-200 p-3 dark:border-gray-800"
                    >
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <span class="font-bold text-gray-600 dark:text-gray-300">Item #@{{ idx + 1 }}</span>
                            <button
                                v-if="items.length > 1"
                                type="button"
                                @click="removeItem(idx)"
                                class="inline-flex min-h-[44px] cursor-pointer items-center rounded-lg bg-rose-50 px-2.5 text-xs font-bold text-rose-700 md:min-h-[30px]"
                            >
                                @tallyLang('tally_sync::app.common.remove')
                            </button>
                        </div>

                        <select
                            v-model="item.stock_item_guid"
                            :name="'items[' + idx + '][stock_item_guid]'"
                            @change="applyStockSelection(item)"
                            class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-2.5 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                        >
                            <option value="">Optional: Pick synced stock item</option>
                            <option v-for="si in stockItems" :key="si.tally_guid" :value="si.tally_guid">@{{ si.name }}</option>
                        </select>

                        <input
                            type="text"
                            :name="'items[' + idx + '][stock_item_name]'"
                            v-model="item.stock_item_name"
                            required
                            placeholder="Item description"
                            class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-2.5 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                        />

                        <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                            <input
                                type="text"
                                :name="'items[' + idx + '][hsn_code]'"
                                v-model="item.hsn_code"
                                placeholder="HSN Code"
                                class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-2.5 font-mono text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                            />
                            <input
                                type="text"
                                :name="'items[' + idx + '][unit]'"
                                v-model="item.unit"
                                placeholder="Unit (NOS)"
                                class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-2.5 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                            />
                        </div>

                        <div class="grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-4">
                            <div class="min-w-0">
                                <label class="mb-0.5 block text-[10px] font-bold text-gray-500">Qty</label>
                                <input
                                    type="number"
                                    step="0.01"
                                    min="0.01"
                                    :name="'items[' + idx + '][qty]'"
                                    v-model.number="item.qty"
                                    required
                                    class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-2 font-mono text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                />
                            </div>
                            <div class="min-w-0">
                                <label class="mb-0.5 block text-[10px] font-bold text-gray-500">Rate (₹)</label>
                                <input
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    :name="'items[' + idx + '][rate]'"
                                    v-model.number="item.rate"
                                    required
                                    class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-2 font-mono text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                />
                            </div>
                            <div class="min-w-0">
                                <label class="mb-0.5 block text-[10px] font-bold text-gray-500">Disc %</label>
                                <input
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    max="100"
                                    :name="'items[' + idx + '][discount_pct]'"
                                    v-model.number="item.discount_pct"
                                    class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-2 font-mono text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                />
                            </div>
                            <div class="min-w-0">
                                <label class="mb-0.5 block text-[10px] font-bold text-gray-500">GST %</label>
                                <input
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    max="100"
                                    :name="'items[' + idx + '][gst_rate]'"
                                    v-model.number="item.gst_rate"
                                    class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-2 font-mono text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                />
                            </div>
                        </div>

                        <div class="text-right font-mono text-[11px] font-bold text-blue-700 dark:text-blue-400">
                            Line Total: ₹@{{ lineTotal(item).toFixed(2) }}
                        </div>
                    </div>
                </div>

                <div>
                    <label class="mb-1 block font-bold text-gray-700 dark:text-gray-200">Terms &amp; Notes</label>
                    <textarea
                        name="terms_text"
                        v-model="termsText"
                        rows="2"
                        placeholder="Delivery schedule, payment terms, validity..."
                        class="w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white p-2.5 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:text-xs"
                    ></textarea>
                </div>

                <div class="flex items-center justify-between rounded-lg bg-gray-50 px-3 py-2 font-mono font-bold dark:bg-gray-800">
                    <span>Estimated Grand Total</span>
                    <span class="text-sm text-blue-700 dark:text-blue-400">₹@{{ grandTotal.toFixed(2) }}</span>
                </div>

                <button type="submit" class="primary-button min-h-[44px] w-full text-xs! md:min-h-[40px]">
                    @{{ isEditing ? 'Update Quotation' : 'Save Quotation' }}
                </button>
            </form>
        </script>

        <script type="module">
            app.component('v-opentally-quotation-form', {
                template: '#v-opentally-quotation-form-template',

                props: {
                    companyId: { type: Number, required: true },
                    defaultDate: { type: String, required: true },
                    storeUrl: { type: String, required: true },
                    updateUrlTemplate: { type: String, required: true },
                    indexUrl: { type: String, required: true },
                    csrfToken: { type: String, required: true },
                    ledgers: { type: Array, default: () => [] },
                    stockItems: { type: Array, default: () => [] },
                    editingQuotation: { type: Object, default: null },
                },

                data() {
                    const eq = this.editingQuotation;
                    const mappedItems = eq && Array.isArray(eq.items) && eq.items.length
                        ? eq.items.map((it) => ({
                            stock_item_guid: it.stock_item_guid || '',
                            stock_item_name: it.stock_item_name || '',
                            hsn_code: it.hsn_code || '',
                            unit: it.unit || 'NOS',
                            qty: Number(it.qty || 1),
                            rate: it.rate !== undefined ? Number(it.rate) : Number((it.rate_paise || 0) / 100),
                            discount_pct: Number(it.discount_pct || 0),
                            gst_rate: Number(it.gst_rate ?? 18),
                        }))
                        : [{ stock_item_guid: '', stock_item_name: '', hsn_code: '', unit: 'NOS', qty: 1, rate: 0, discount_pct: 0, gst_rate: 18 }];

                    return {
                        partyLedgerGuid: eq?.party_ledger_guid || '',
                        partyName: eq?.party_name || '',
                        partyMobile: eq?.party_mobile || '',
                        partyGstin: eq?.party_gstin || '',
                        quoteDate: eq?.quote_date || this.defaultDate,
                        validUntil: eq?.valid_until || '',
                        termsText: eq?.terms_text || '',
                        items: mappedItems,
                    };
                },

                computed: {
                    isEditing() {
                        return Boolean(this.editingQuotation && this.editingQuotation.id);
                    },

                    formAction() {
                        if (this.isEditing) {
                            return this.updateUrlTemplate.replace('999999', String(this.editingQuotation.id));
                        }

                        return this.storeUrl;
                    },

                    grandTotal() {
                        return this.items.reduce((sum, item) => sum + this.lineTotal(item), 0);
                    },
                },

                methods: {
                    applyLedgerSelection() {
                        const match = this.ledgers.find((l) => l.tally_guid === this.partyLedgerGuid);

                        if (match) {
                            this.partyName = match.name || '';
                            this.partyMobile = match.mobile || '';
                            this.partyGstin = match.gstin || '';
                        }
                    },

                    applyStockSelection(item) {
                        const match = this.stockItems.find((s) => s.tally_guid === item.stock_item_guid);

                        if (match) {
                            item.stock_item_name = match.name || '';
                            item.hsn_code = match.hsn_code || '';
                            item.unit = match.base_unit || 'NOS';
                            item.gst_rate = Number(match.gst_rate || 0);
                            item.rate = Number(match.standard_price || match.closing_rate || 0);
                        }
                    },

                    addItem() {
                        this.items.push({
                            stock_item_guid: '',
                            stock_item_name: '',
                            hsn_code: '',
                            unit: 'NOS',
                            qty: 1,
                            rate: 0,
                            discount_pct: 0,
                            gst_rate: 18,
                        });
                    },

                    removeItem(idx) {
                        this.items.splice(idx, 1);
                    },

                    lineTotal(item) {
                        const gross = Math.max(0, Number(item.qty || 0)) * Math.max(0, Number(item.rate || 0));
                        const disc = Math.min(100, Math.max(0, Number(item.discount_pct || 0)));
                        const taxable = gross * (1 - disc / 100);

                        return taxable + (taxable * (Math.max(0, Number(item.gst_rate || 0)) / 100));
                    },
                },
            });
        </script>
    @endPushOnce
</x-admin::layouts>
