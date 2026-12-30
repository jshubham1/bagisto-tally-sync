<x-admin::layouts>
    <x-slot:title>
        @tallyLang('tally_sync::app.vouchers.create-entry')
    </x-slot>

    @include('tally_sync::admin.partials.header', [
        'pageTitle' => tally_t('tally_sync::app.vouchers.create-entry'),
        'pageSubtitle' => tally_t('tally_sync::app.vouchers.mode-optional'),
    ])

    @if (! $activeCompany)
        @include('tally_sync::admin.partials.empty-company')
    @else
        <v-opentally-voucher-composer
            :company-id="{{ (int) $activeCompany->id }}"
            :is-non-gst-book="{{ ! empty($isNonGstBook) ? 'true' : 'false' }}"
            initial-type="{{ $selectedType }}"
            default-date="{{ $defaultDate }}"
            preview-url="{{ route('admin.tally_sync.vouchers.preview') }}"
            store-url="{{ route('admin.tally_sync.vouchers.store') }}"
            csrf-token="{{ csrf_token() }}"
            :ledgers='@json($ledgers)'
            :bank-ledgers='@json($bankLedgers ?? [])'
            :stock-items='@json($stockItems)'
            :stock-groups='@json($stockGroups ?? [])'
            :godowns='@json($godowns)'
            :outstanding-bills='@json($outstandingBills ?? [])'
            :gst-states='@json($gstStates ?? [])'
            :voucher-types='@json($voucherTypes)'
        ></v-opentally-voucher-composer>
    @endif

    @pushOnce('scripts')
        <script
            type="text/x-template"
            id="v-opentally-voucher-composer-template"
        >
            <div class="grid grid-cols-1 gap-5 lg:grid-cols-3">
                <div class="box-shadow min-w-0 rounded-xl bg-white p-4 dark:bg-gray-900 sm:p-5 lg:col-span-2">
                    <div
                        v-if="isNonGstBook"
                        class="mb-4 flex flex-wrap items-center gap-2 rounded-xl border border-amber-300 bg-amber-50 px-3.5 py-2.5 text-xs font-semibold text-amber-900 dark:border-amber-700 dark:bg-amber-950/60 dark:text-amber-200"
                    >
                        <span class="inline-flex rounded bg-amber-500 px-2 py-0.5 text-[10px] font-extrabold uppercase tracking-wider text-white">
                            @tallyLang('tally_sync::app.books.non-gst-short')
                        </span>
                        <span>@tallyLang('tally_sync::app.books.composer-non-gst-notice')</span>
                    </div>

                    <div class="mb-4 grid grid-cols-1 gap-3 sm:grid-cols-3">
                        <div class="min-w-0">
                            <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Entry Type</label>
                            <select
                                v-model="form.entity_type"
                                @change="onEntityTypeChanged"
                                class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base font-semibold dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                            >
                                <optgroup label="14 Tally Voucher Types">
                                    <option v-for="vt in voucherTypes" :key="vt" :value="vt">@{{ vt.replace(/_/g, ' ').toUpperCase() }}</option>
                                </optgroup>
                                <optgroup label="Masters">
                                    <option value="ledger">PARTY / GENERAL LEDGER</option>
                                    <option value="stock_item">STOCK ITEM MASTER</option>
                                </optgroup>
                            </select>
                        </div>

                        <div v-if="! isMasterMode" class="min-w-0">
                            <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Voucher Date</label>
                            <input
                                type="date"
                                v-model="form.voucher_date"
                                class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                            />
                        </div>

                        <div v-if="! isMasterMode" class="min-w-0">
                            <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Posting Mode</label>
                            <select
                                v-model="form.posting_mode"
                                :disabled="form.entity_type === 'quotation'"
                                class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base font-semibold dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                            >
                                <option value="optional">Optional / Draft (Ctrl+L in Tally)</option>
                                <option value="regular">Regular (Direct to Tally Books)</option>
                            </select>
                        </div>

                        <div v-if="isMasterMode" class="min-w-0">
                            <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Action</label>
                            <select
                                v-model="form.tally_action"
                                class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base font-semibold dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                            >
                                <option value="create">Create New Master</option>
                                <option value="alter">Alter Existing Master</option>
                            </select>
                        </div>

                        <div v-if="isMasterMode && form.tally_action === 'alter'" class="min-w-0">
                            <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Target Synced Master</label>
                            <select
                                v-model="form.target_tally_guid"
                                @change="prefillMasterForAlter"
                                class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                            >
                                <option value="">Select existing master</option>
                                <option
                                    v-for="item in (form.entity_type === 'ledger' ? ledgers : stockItems)"
                                    :key="item.tally_guid"
                                    :value="item.tally_guid"
                                >
                                    @{{ item.name }}
                                </option>
                            </select>
                        </div>
                    </div>

                    <div v-if="isMasterMode" class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div class="min-w-0">
                            <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Master Name</label>
                            <input
                                type="text"
                                v-model="form.master_name"
                                class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                            />
                        </div>
                        <div class="min-w-0">
                            <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Parent Group</label>
                            <input
                                type="text"
                                v-model="form.parent_group"
                                :list="form.entity_type === 'stock_item' ? 'tally-stock-groups-list' : 'tally-ledger-groups-list'"
                                :placeholder="form.entity_type === 'ledger' ? 'Sundry Debtors' : 'Primary'"
                                class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                            />
                            <datalist id="tally-ledger-groups-list">
                                <option value="Sundry Debtors"></option>
                                <option value="Sundry Creditors"></option>
                                <option value="Sales Accounts"></option>
                                <option value="Purchase Accounts"></option>
                                <option value="Indirect Expenses"></option>
                                <option value="Direct Expenses"></option>
                                <option value="Bank Accounts"></option>
                                <option value="Cash-in-Hand"></option>
                            </datalist>
                            <datalist id="tally-stock-groups-list">
                                <option v-for="sg in stockGroups" :key="sg.tally_guid" :value="sg.name"></option>
                            </datalist>
                        </div>

                        <template v-if="form.entity_type === 'ledger'">
                            <div class="min-w-0">
                                <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Party GSTIN</label>
                                <input
                                    type="text"
                                    v-model="form.party_gstin"
                                    placeholder="15-char GSTIN or leave blank"
                                    class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 font-mono text-base uppercase dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                />
                            </div>
                            <div class="min-w-0">
                                <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">GST Registration Type</label>
                                <select
                                    v-model="form.gst_registration_type"
                                    class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                >
                                    <option value="Regular">Regular</option>
                                    <option value="Composition">Composition</option>
                                    <option value="Unregistered">Unregistered / Consumer</option>
                                </select>
                            </div>
                            <div class="min-w-0">
                                <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">State / Place of Supply</label>
                                <select
                                    v-model="form.state_name"
                                    class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                >
                                    <option value="">Select state</option>
                                    <option v-for="(stateName, code) in gstStates" :key="code" :value="stateName">@{{ code }} - @{{ stateName }}</option>
                                </select>
                            </div>
                            <div class="min-w-0">
                                <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Pincode</label>
                                <input
                                    type="text"
                                    v-model="form.pincode"
                                    placeholder="302001"
                                    class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 font-mono text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                />
                            </div>
                            <div class="min-w-0">
                                <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Mobile</label>
                                <input
                                    type="text"
                                    v-model="form.mobile"
                                    class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                />
                            </div>
                            <div class="min-w-0">
                                <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Email</label>
                                <input
                                    type="email"
                                    v-model="form.email"
                                    class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                />
                            </div>
                            <div class="min-w-0">
                                <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Credit Period (Days)</label>
                                <input
                                    type="number"
                                    min="0"
                                    v-model.number="form.credit_days"
                                    class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                />
                            </div>
                            <div class="min-w-0">
                                <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Opening Balance (₹)</label>
                                <input
                                    type="number"
                                    step="0.01"
                                    v-model.number="form.opening_balance"
                                    class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 font-mono text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                />
                            </div>
                            <div class="min-w-0 sm:col-span-2">
                                <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Mailing Address (One Line Per Row)</label>
                                <textarea
                                    v-model="form.address_text"
                                    rows="3"
                                    placeholder="Plot 42, Industrial Area&#10;Jaipur, Rajasthan"
                                    class="w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white p-2.5 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:text-xs"
                                ></textarea>
                            </div>
                            <div class="sm:col-span-2">
                                <label class="inline-flex min-h-[44px] cursor-pointer items-center gap-2 text-xs font-semibold md:min-h-[34px]">
                                    <input type="checkbox" v-model="form.is_bill_wise_on" class="h-5 w-5 rounded border-gray-300" />
                                    <span>Maintain Bill-by-Bill Balances (Agst Ref / New Ref)</span>
                                </label>
                            </div>
                        </template>

                        <template v-if="form.entity_type === 'stock_item'">
                            <div class="min-w-0">
                                <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Base Unit (UOM)</label>
                                <input
                                    type="text"
                                    v-model="form.base_unit"
                                    placeholder="NOS"
                                    class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                />
                            </div>
                            <div class="min-w-0">
                                <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Part No. / SKU</label>
                                <input
                                    type="text"
                                    v-model="form.part_no"
                                    class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 font-mono text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                />
                            </div>
                            <div class="min-w-0">
                                <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">HSN Code</label>
                                <input
                                    type="text"
                                    v-model="form.hsn_code"
                                    class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 font-mono text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                />
                            </div>
                            <div class="min-w-0">
                                <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">GST Rate %</label>
                                <input
                                    type="number"
                                    step="0.01"
                                    v-model.number="form.gst_rate"
                                    class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                />
                            </div>
                            <div class="min-w-0">
                                <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Supply Type</label>
                                <select
                                    v-model="form.gst_type_of_supply"
                                    class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                >
                                    <option value="Goods">Goods</option>
                                    <option value="Services">Services</option>
                                </select>
                            </div>
                            <div class="min-w-0">
                                <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Taxability</label>
                                <select
                                    v-model="form.taxability"
                                    class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                >
                                    <option value="Taxable">Taxable</option>
                                    <option value="Exempt">Exempt</option>
                                    <option value="Nil Rated">Nil Rated</option>
                                </select>
                            </div>
                            <div class="min-w-0">
                                <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Opening Qty</label>
                                <input
                                    type="number"
                                    step="0.01"
                                    v-model.number="form.opening_qty"
                                    class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 font-mono text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                />
                            </div>
                            <div class="min-w-0">
                                <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Opening Rate (₹)</label>
                                <input
                                    type="number"
                                    step="0.01"
                                    v-model.number="form.opening_rate"
                                    class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 font-mono text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                />
                            </div>
                        </template>
                    </div>

                    <div v-else class="space-y-4">
                        <div v-if="! isStockJournal" class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                            <div class="min-w-0">
                                <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Party Ledger (Synced)</label>
                                <select
                                    v-model="form.party_ledger_guid"
                                    @change="syncPartyDetails"
                                    class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                >
                                    <option value="">Select synced ledger</option>
                                    <option v-for="l in ledgers" :key="l.tally_guid" :value="l.tally_guid">@{{ l.name }}</option>
                                </select>
                            </div>
                            <div class="min-w-0">
                                <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">
                                    Party GSTIN <span v-if="isNonGstBook" class="font-normal text-gray-400">(Optional)</span>
                                </label>
                                <input
                                    type="text"
                                    v-model="form.party_gstin"
                                    :placeholder="isNonGstBook ? 'Optional in Non-GST books' : 'URP or 15-char GSTIN'"
                                    class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 font-mono text-base uppercase dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                />
                            </div>
                            <div class="min-w-0">
                                <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Place of Supply</label>
                                <select
                                    v-model="form.place_of_supply"
                                    class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                >
                                    <option value="">Company Default State</option>
                                    <option v-for="(stateName, code) in gstStates" :key="code" :value="stateName">@{{ code }} - @{{ stateName }}</option>
                                </select>
                            </div>
                            <div class="min-w-0">
                                <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Reference / Supplier Bill No.</label>
                                <input
                                    type="text"
                                    v-model="form.reference_no"
                                    class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                />
                            </div>
                            <div class="min-w-0">
                                <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Reference / Bill Date</label>
                                <input
                                    type="date"
                                    v-model="form.reference_date"
                                    class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                />
                            </div>
                            <div class="min-w-0">
                                <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Cost Centre (Optional)</label>
                                <input
                                    type="text"
                                    v-model="form.cost_centre_name"
                                    placeholder="Branch / Salesperson"
                                    class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                />
                            </div>
                        </div>

                        <div v-if="isCnDn" class="rounded-xl border border-amber-200 bg-amber-50/50 p-3.5 dark:border-amber-900 dark:bg-amber-950/30">
                            <h3 class="mb-2.5 text-xs font-bold uppercase text-amber-900 dark:text-amber-200">
                                @tallyLang('tally_sync::app.vouchers.cn-dn-details')
                            </h3>
                            <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                                <div class="min-w-0">
                                    <label class="mb-1 block text-[11px] font-bold text-gray-700 dark:text-gray-200">Original Invoice No.</label>
                                    <input
                                        type="text"
                                        v-model="form.original_invoice_no"
                                        placeholder="INV-26-001"
                                        class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 font-mono text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                    />
                                </div>
                                <div class="min-w-0">
                                    <label class="mb-1 block text-[11px] font-bold text-gray-700 dark:text-gray-200">Original Invoice Date</label>
                                    <input
                                        type="date"
                                        v-model="form.original_invoice_date"
                                        class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                    />
                                </div>
                                <div class="min-w-0">
                                    <label class="mb-1 block text-[11px] font-bold text-gray-700 dark:text-gray-200">GST Reason</label>
                                    <select
                                        v-model="form.gst_reason"
                                        class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                    >
                                        <option value="01-Sales Return">01 - Sales Return</option>
                                        <option value="02-Post Sale Discount">02 - Post Sale Discount</option>
                                        <option value="03-Deficiency in services">03 - Deficiency in Services</option>
                                        <option value="04-Correction in Invoice">04 - Correction in Invoice</option>
                                        <option value="05-Change in POS">05 - Change in POS</option>
                                        <option value="07-Others">07 - Others</option>
                                    </select>
                                </div>
                            </div>
                        </div>

                        <div v-if="supportsInventoryLines" class="rounded-xl border border-blue-200 bg-blue-50/30 p-3.5 dark:border-blue-900 dark:bg-blue-950/20">
                            <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                                <div>
                                    <h3 class="text-xs font-bold uppercase text-blue-900 dark:text-blue-200">
                                        @tallyLang('tally_sync::app.vouchers.inventory-lines')
                                    </h3>
                                    <p class="text-[11px] text-gray-500 dark:text-gray-400">
                                        @{{ isStockJournal ? 'Add at least one Outward (source) and one Inward (destination) row for godown transfer or adjustment.' : (isNonGstBook ? 'Leave Dr/Cr rows empty to auto-generate balanced Non-GST accounting legs without tax.' : 'Leave Dr/Cr rows empty to auto-generate GST accounting legs from these item lines.') }}
                                    </p>
                                </div>
                                <button
                                    type="button"
                                    @click="addInventoryLine(isStockJournal ? 'in' : '')"
                                    class="secondary-button min-h-[44px] text-xs! md:min-h-[36px]"
                                >
                                    @tallyLang('tally_sync::app.common.add-item')
                                </button>
                            </div>

                            <div class="space-y-3">
                                <div
                                    v-for="(line, idx) in form.lines"
                                    :key="'line-' + idx"
                                    class="rounded-lg border border-gray-200 bg-white p-3 dark:border-gray-800 dark:bg-gray-900"
                                >
                                    <div class="grid grid-cols-1 gap-2.5 sm:grid-cols-2 lg:grid-cols-12">
                                        <div v-if="isStockJournal" class="min-w-0 lg:col-span-2">
                                            <label class="mb-1 block text-[10px] font-bold uppercase text-gray-500">Direction</label>
                                            <select
                                                v-model="line.direction"
                                                class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-2 text-base font-bold dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                            >
                                                <option value="out">@tallyLang('tally_sync::app.vouchers.outward-consumption')</option>
                                                <option value="in">@tallyLang('tally_sync::app.vouchers.inward-production')</option>
                                            </select>
                                        </div>

                                        <div class="min-w-0" :class="isStockJournal ? 'lg:col-span-4' : 'lg:col-span-4'">
                                            <label class="mb-1 block text-[10px] font-bold uppercase text-gray-500">Stock Item</label>
                                            <select
                                                v-model="line.stock_item_guid"
                                                @change="syncStockLine(line)"
                                                class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-2 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                            >
                                                <option value="">Select synced item</option>
                                                <option v-for="si in stockItems" :key="si.tally_guid" :value="si.tally_guid">
                                                    @{{ si.name }} (@{{ si.closing_qty }} @{{ si.base_unit || 'NOS' }})
                                                </option>
                                            </select>
                                        </div>

                                        <div class="min-w-0" :class="isStockJournal ? 'lg:col-span-3' : 'lg:col-span-3'">
                                            <label class="mb-1 block text-[10px] font-bold uppercase text-gray-500">Godown</label>
                                            <select
                                                v-model="line.godown_name"
                                                class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-2 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                            >
                                                <option value="">Main Location</option>
                                                <option v-for="gd in godowns" :key="gd.tally_guid" :value="gd.name">@{{ gd.name }}</option>
                                            </select>
                                        </div>

                                        <div class="min-w-0 lg:col-span-2">
                                            <label class="mb-1 block text-[10px] font-bold uppercase text-gray-500">Qty</label>
                                            <input
                                                type="number"
                                                step="0.01"
                                                min="0"
                                                v-model.number="line.qty"
                                                class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-2 font-mono text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                            />
                                        </div>

                                        <div class="min-w-0" :class="isStockJournal ? 'lg:col-span-2' : 'lg:col-span-2'">
                                            <label class="mb-1 block text-[10px] font-bold uppercase text-gray-500">Rate (₹)</label>
                                            <input
                                                type="number"
                                                step="0.01"
                                                min="0"
                                                v-model.number="line.rate"
                                                class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-2 font-mono text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                            />
                                        </div>

                                        <div v-if="! isStockJournal" class="min-w-0 lg:col-span-2">
                                            <label class="mb-1 block text-[10px] font-bold uppercase text-gray-500">Disc %</label>
                                            <input
                                                type="number"
                                                step="0.01"
                                                min="0"
                                                max="100"
                                                v-model.number="line.discount_pct"
                                                class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-2 font-mono text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                            />
                                        </div>

                                        <div v-if="! isStockJournal" class="min-w-0 lg:col-span-3">
                                            <label class="mb-1 block text-[10px] font-bold uppercase text-gray-500">
                                                @{{ isNonGstBook ? 'HSN (Optional)' : 'HSN Code' }}
                                            </label>
                                            <input
                                                type="text"
                                                v-model="line.hsn_code"
                                                :placeholder="isNonGstBook ? 'Optional' : '8302'"
                                                class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-2 font-mono text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                            />
                                        </div>

                                        <div v-if="! isStockJournal" class="min-w-0 lg:col-span-2">
                                            <label class="mb-1 block text-[10px] font-bold uppercase text-gray-500">
                                                @{{ isNonGstBook ? 'GST % (0)' : 'GST %' }}
                                            </label>
                                            <input
                                                type="number"
                                                step="0.01"
                                                min="0"
                                                max="100"
                                                v-model.number="line.gst_rate"
                                                class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-2 font-mono text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                            />
                                        </div>

                                        <div class="flex items-end justify-between gap-2 sm:col-span-2 lg:col-span-5">
                                            <div class="text-xs">
                                                <span class="text-gray-500">Taxable:</span>
                                                <span class="font-mono font-bold">₹@{{ formatMoney(lineTaxable(line)) }}</span>
                                                <span v-if="! isStockJournal" class="ml-2 text-gray-500">Total:</span>
                                                <span v-if="! isStockJournal" class="font-mono font-extrabold text-blue-700 dark:text-blue-400">₹@{{ formatMoney(lineGrandTotal(line)) }}</span>
                                            </div>
                                            <button
                                                type="button"
                                                @click="removeInventoryLine(idx)"
                                                class="inline-flex min-h-[44px] cursor-pointer items-center justify-center rounded-lg bg-rose-50 px-3 text-xs font-bold text-rose-700 hover:bg-rose-100 md:min-h-[36px]"
                                            >
                                                @tallyLang('tally_sync::app.common.remove')
                                            </button>
                                        </div>
                                    </div>
                                </div>

                                <div v-if="form.lines.length > 0" class="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-white px-3 py-2 text-xs font-bold dark:bg-gray-900">
                                    <span>Items Summary (@{{ form.lines.length }} lines)</span>
                                    <div class="flex flex-wrap items-center gap-3 font-mono">
                                        <span>@{{ isNonGstBook ? 'Subtotal' : 'Taxable' }}: ₹@{{ formatMoney(itemsTotals.taxable) }}</span>
                                        <span v-if="! isStockJournal && (! isNonGstBook || itemsTotals.tax > 0)">GST: ₹@{{ formatMoney(itemsTotals.tax) }}</span>
                                        <span class="text-blue-700 dark:text-blue-400">Grand Total: ₹@{{ formatMoney(itemsTotals.grand) }}</span>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <details
                            v-if="supportsBillBankAllocations"
                            :open="isReceiptOrPayment"
                            class="rounded-xl border border-gray-200 p-3.5 dark:border-gray-800"
                        >
                            <summary class="flex min-h-[44px] cursor-pointer list-none items-center justify-between text-xs font-bold uppercase text-gray-700 dark:text-gray-200 md:min-h-[32px]">
                                <span>@tallyLang('tally_sync::app.vouchers.bill-allocations') &amp; @tallyLang('tally_sync::app.vouchers.bank-allocations')</span>
                                <span class="text-[11px] font-semibold text-blue-600">Toggle</span>
                            </summary>

                            <div class="mt-3 space-y-4">
                                <div>
                                    <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                                        <div class="text-xs font-bold text-gray-700 dark:text-gray-200">@tallyLang('tally_sync::app.vouchers.bill-allocations')</div>
                                        <button
                                            type="button"
                                            @click="addBillAllocation"
                                            class="secondary-button min-h-[44px] text-xs! md:min-h-[34px]"
                                        >
                                            + Add Bill Ref
                                        </button>
                                    </div>

                                    <div v-if="partyBills.length > 0" class="mb-2 text-[11px] text-emerald-700 dark:text-emerald-400">
                                        @{{ partyBills.length }} pending bill(s) loaded for selected party.
                                    </div>

                                    <div class="space-y-2">
                                        <div
                                            v-for="(alloc, bIdx) in form.bill_allocations"
                                            :key="'bill-' + bIdx"
                                            class="grid grid-cols-1 gap-2 rounded-lg border border-gray-200 p-2.5 dark:border-gray-800 sm:grid-cols-12"
                                        >
                                            <select
                                                v-model="alloc.bill_type"
                                                class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-2 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 sm:col-span-3 md:min-h-[38px] md:text-xs"
                                            >
                                                <option value="Agst Ref">Agst Ref</option>
                                                <option value="New Ref">New Ref</option>
                                                <option value="Advance">Advance</option>
                                                <option value="On Account">On Account</option>
                                            </select>

                                            <div class="min-w-0 sm:col-span-5">
                                                <select
                                                    v-if="alloc.bill_type === 'Agst Ref' && partyBills.length > 0"
                                                    v-model="alloc.name"
                                                    @change="prefillBillAmount(alloc)"
                                                    class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-2 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                                >
                                                    <option value="">Select pending bill</option>
                                                    <option v-for="pb in partyBills" :key="pb.bill_name" :value="pb.bill_name">
                                                        @{{ pb.bill_name }} (Due @{{ pb.due_date || pb.bill_date }} · ₹@{{ Math.abs(Number(pb.pending_amount || 0)).toFixed(2) }})
                                                    </option>
                                                </select>
                                                <input
                                                    v-else
                                                    type="text"
                                                    v-model="alloc.name"
                                                    placeholder="Bill Reference No."
                                                    class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-2 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                                />
                                            </div>

                                            <input
                                                type="number"
                                                step="0.01"
                                                min="0"
                                                v-model.number="alloc.amount"
                                                placeholder="Amount ₹"
                                                class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-2 font-mono text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 sm:col-span-3 md:min-h-[38px] md:text-xs"
                                            />

                                            <button
                                                type="button"
                                                @click="removeBillAllocation(bIdx)"
                                                class="min-h-[44px] cursor-pointer rounded-lg bg-rose-50 px-2 text-xs font-bold text-rose-700 sm:col-span-1 md:min-h-[38px]"
                                            >
                                                &times;
                                            </button>
                                        </div>
                                    </div>
                                </div>

                                <div class="border-t border-gray-100 pt-3 dark:border-gray-800">
                                    <div class="mb-2 text-xs font-bold text-gray-700 dark:text-gray-200">@tallyLang('tally_sync::app.vouchers.bank-allocations')</div>
                                    <div class="grid grid-cols-1 gap-2.5 sm:grid-cols-2 lg:grid-cols-5">
                                        <select
                                            v-model="form.bank_allocation.payment_mode"
                                            class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-2.5 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                        >
                                            <option value="">No Bank Instrument</option>
                                            <option value="upi">UPI</option>
                                            <option value="neft">NEFT</option>
                                            <option value="rtgs">RTGS</option>
                                            <option value="imps">IMPS</option>
                                            <option value="cheque">Cheque</option>
                                            <option value="cash">Cash</option>
                                            <option value="card">Card</option>
                                        </select>

                                        <select
                                            v-model="form.bank_allocation.bank_ledger_name"
                                            class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-2.5 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                        >
                                            <option value="">Select Bank / Cash Ledger</option>
                                            <option v-for="bl in bankLedgers" :key="bl.tally_guid" :value="bl.name">@{{ bl.name }}</option>
                                        </select>

                                        <input
                                            type="text"
                                            v-model="form.bank_allocation.instrument_number"
                                            placeholder="Cheque / UTR No."
                                            class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-2.5 font-mono text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                        />

                                        <input
                                            type="date"
                                            v-model="form.bank_allocation.instrument_date"
                                            class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-2.5 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                        />

                                        <input
                                            type="number"
                                            step="0.01"
                                            min="0"
                                            v-model.number="form.bank_allocation.amount"
                                            placeholder="Instrument ₹"
                                            class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-2.5 font-mono text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                        />
                                    </div>
                                </div>
                            </div>
                        </details>

                        <div v-if="! isStockJournal">
                            <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                                <h3 class="text-xs font-bold uppercase text-gray-600 dark:text-gray-300">Dr / Cr Accounting Entries (Zero-Sum Checked)</h3>
                                <button
                                    type="button"
                                    @click="addLedgerRow"
                                    class="secondary-button min-h-[44px] text-xs! md:min-h-[36px]"
                                >
                                    + Add Ledger Leg
                                </button>
                            </div>

                            <div class="space-y-2">
                                <div
                                    v-for="(row, idx) in form.ledger_entries"
                                    :key="idx"
                                    class="grid grid-cols-1 gap-2 rounded-lg border border-gray-200 p-2.5 dark:border-gray-800 sm:grid-cols-12"
                                >
                                    <select
                                        v-model="row.ledger_guid"
                                        @change="syncRowLedger(row)"
                                        class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-2 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 sm:col-span-5 md:min-h-[38px] md:text-xs"
                                    >
                                        <option value="">Select synced ledger</option>
                                        <option v-for="l in ledgers" :key="l.tally_guid" :value="l.tally_guid">@{{ l.name }}</option>
                                    </select>
                                    <select
                                        v-model="row.polarity"
                                        class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-2 text-base font-bold dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 sm:col-span-2 md:min-h-[38px] md:text-xs"
                                    >
                                        <option value="dr">Dr (-)</option>
                                        <option value="cr">Cr (+)</option>
                                    </select>
                                    <input
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        v-model.number="row.amount"
                                        placeholder="0.00"
                                        class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-2 font-mono text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 sm:col-span-4 md:min-h-[38px] md:text-xs"
                                    />
                                    <button
                                        type="button"
                                        @click="removeLedgerRow(idx)"
                                        class="min-h-[44px] cursor-pointer rounded-lg bg-rose-50 px-2 text-xs font-bold text-rose-700 sm:col-span-1 md:min-h-[38px]"
                                    >
                                        &times;
                                    </button>
                                </div>
                            </div>
                        </div>

                        <div class="min-w-0">
                            <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Narration</label>
                            <textarea
                                v-model="form.narration"
                                rows="2"
                                class="w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white p-2.5 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:text-xs"
                            ></textarea>
                        </div>
                    </div>

                    <div class="mt-5 flex flex-col gap-2 sm:flex-row sm:items-center">
                        <button
                            type="button"
                            @click="runPreview"
                            :disabled="busy"
                            class="secondary-button min-h-[44px] w-full whitespace-normal px-4 py-2 text-center text-xs! sm:w-auto md:min-h-[40px]"
                        >
                            @tallyLang('tally_sync::app.vouchers.preview-impact')
                        </button>
                        <button
                            type="button"
                            @click="submitOutbox"
                            :disabled="busy"
                            class="primary-button min-h-[44px] w-full whitespace-normal px-4 py-2 text-center text-xs! sm:w-auto md:min-h-[40px]"
                        >
                            @tallyLang('tally_sync::app.vouchers.submit-outbox')
                        </button>
                    </div>

                    <div
                        v-if="errorMessage"
                        class="mt-4 rounded-lg border border-rose-300 bg-rose-50 p-3 text-xs font-semibold text-rose-800 dark:border-rose-900 dark:bg-rose-950/50 dark:text-rose-200"
                    >
                        @{{ errorMessage }}
                    </div>

                    <div
                        v-if="successMessage"
                        class="mt-4 rounded-lg border border-emerald-300 bg-emerald-50 p-3 text-xs font-semibold text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950/50 dark:text-emerald-200"
                    >
                        @{{ successMessage }}
                    </div>
                </div>

                <div class="box-shadow min-w-0 rounded-xl bg-white p-4 dark:bg-gray-900 sm:p-5">
                    <h2 class="mb-3 text-sm font-bold text-gray-900 dark:text-white">
                        Dr / Cr Dry-Run Impact
                    </h2>

                    <div v-if="preview" class="space-y-3 text-xs">
                        <div class="flex items-center justify-between rounded-lg bg-gray-50 px-3 py-2 dark:bg-gray-800">
                            <span>Posting Mode</span>
                            <span class="font-bold uppercase">@{{ preview.posting_mode }}</span>
                        </div>
                        <div class="flex items-center justify-between rounded-lg bg-gray-50 px-3 py-2 dark:bg-gray-800">
                            <span>GST Mode</span>
                            <span class="font-bold uppercase">@{{ preview.gst_mode }}</span>
                        </div>
                        <div class="flex items-center justify-between rounded-lg bg-gray-50 px-3 py-2 dark:bg-gray-800">
                            <span>Zero-Sum Balanced</span>
                            <span class="font-bold" :class="preview.is_balanced ? 'text-emerald-600' : 'text-rose-600'">
                                @{{ preview.is_balanced ? 'YES (0 paise diff)' : 'UNBALANCED' }}
                            </span>
                        </div>

                        <div v-if="preview.debit_lines && preview.debit_lines.length">
                            <div class="mb-1 font-bold text-gray-500">DEBIT (Dr)</div>
                            <div
                                v-for="(line, i) in preview.debit_lines"
                                :key="'d'+i"
                                class="flex justify-between gap-2 border-b border-gray-100 py-1 dark:border-gray-800"
                            >
                                <span class="truncate">@{{ line.ledger_name }}</span>
                                <span class="shrink-0 font-mono font-bold">@{{ line.display }}</span>
                            </div>
                        </div>

                        <div v-if="preview.credit_lines && preview.credit_lines.length">
                            <div class="mb-1 font-bold text-gray-500">CREDIT (Cr)</div>
                            <div
                                v-for="(line, i) in preview.credit_lines"
                                :key="'c'+i"
                                class="flex justify-between gap-2 border-b border-gray-100 py-1 dark:border-gray-800"
                            >
                                <span class="truncate">@{{ line.ledger_name }}</span>
                                <span class="shrink-0 font-mono font-bold">@{{ line.display }}</span>
                            </div>
                        </div>
                    </div>

                    <p v-else class="text-xs text-gray-500">
                        Click preview to validate zero-sum paise balance, Indian GST state code, FY date lock, and Maker-Checker policy before queueing.
                    </p>
                </div>
            </div>
        </script>

        <script type="module">
            app.component('v-opentally-voucher-composer', {
                template: '#v-opentally-voucher-composer-template',

                props: {
                    companyId: { type: Number, required: true },
                    isNonGstBook: { type: Boolean, default: false },
                    initialType: { type: String, default: 'sales' },
                    defaultDate: { type: String, required: true },
                    previewUrl: { type: String, required: true },
                    storeUrl: { type: String, required: true },
                    csrfToken: { type: String, required: true },
                    ledgers: { type: Array, default: () => [] },
                    bankLedgers: { type: Array, default: () => [] },
                    stockItems: { type: Array, default: () => [] },
                    stockGroups: { type: Array, default: () => [] },
                    godowns: { type: Array, default: () => [] },
                    outstandingBills: { type: Array, default: () => [] },
                    gstStates: { type: Object, default: () => ({}) },
                    voucherTypes: { type: Array, default: () => [] },
                },

                data() {
                    const initialLines = this.initialType === 'stock_journal'
                        ? [
                            { stock_item_guid: '', stock_item_name: '', godown_name: '', direction: 'out', unit: 'NOS', qty: 1, rate: 0, discount_pct: 0, hsn_code: '', gst_rate: 0 },
                            { stock_item_guid: '', stock_item_name: '', godown_name: '', direction: 'in', unit: 'NOS', qty: 1, rate: 0, discount_pct: 0, hsn_code: '', gst_rate: 0 },
                        ]
                        : [];

                    return {
                        busy: false,
                        errorMessage: '',
                        successMessage: '',
                        preview: null,
                        form: {
                            entity_type: this.initialType,
                            tally_action: 'create',
                            target_tally_guid: '',
                            posting_mode: 'optional',
                            voucher_date: this.defaultDate,
                            reference_no: '',
                            reference_date: '',
                            original_invoice_no: '',
                            original_invoice_date: '',
                            gst_reason: '01-Sales Return',
                            party_ledger_guid: '',
                            party_name: '',
                            party_gstin: '',
                            place_of_supply: '',
                            state_name: '',
                            cost_centre_name: '',
                            narration: '',
                            master_name: '',
                            parent_group: '',
                            gst_registration_type: this.isNonGstBook ? 'Unregistered' : 'Regular',
                            pincode: '',
                            mobile: '',
                            email: '',
                            address_text: '',
                            credit_days: 0,
                            opening_balance: 0,
                            is_bill_wise_on: true,
                            base_unit: 'NOS',
                            part_no: '',
                            hsn_code: '',
                            gst_rate: this.isNonGstBook ? 0 : 18,
                            gst_type_of_supply: 'Goods',
                            taxability: this.isNonGstBook ? 'Exempt' : 'Taxable',
                            opening_qty: 0,
                            opening_rate: 0,
                            lines: initialLines,
                            bill_allocations: [],
                            bank_allocation: {
                                payment_mode: '',
                                bank_ledger_name: '',
                                instrument_number: '',
                                instrument_date: this.defaultDate,
                                amount: 0,
                            },
                            ledger_entries: [
                                { ledger_guid: '', ledger_name: '', polarity: 'dr', amount: 0, is_party_ledger: true },
                                { ledger_guid: '', ledger_name: '', polarity: 'cr', amount: 0, is_party_ledger: false },
                            ],
                        },
                    };
                },

                computed: {
                    isMasterMode() {
                        return this.form.entity_type === 'ledger' || this.form.entity_type === 'stock_item';
                    },

                    isStockJournal() {
                        return this.form.entity_type === 'stock_journal';
                    },

                    isCnDn() {
                        return this.form.entity_type === 'credit_note' || this.form.entity_type === 'debit_note';
                    },

                    isReceiptOrPayment() {
                        return this.form.entity_type === 'receipt' || this.form.entity_type === 'payment';
                    },

                    supportsInventoryLines() {
                        return [
                            'sales',
                            'sales_order',
                            'delivery_note',
                            'credit_note',
                            'purchase',
                            'purchase_order',
                            'receipt_note',
                            'debit_note',
                            'stock_journal',
                        ].includes(this.form.entity_type);
                    },

                    supportsBillBankAllocations() {
                        return ['receipt', 'payment', 'sales', 'purchase', 'contra'].includes(this.form.entity_type);
                    },

                    partyBills() {
                        if (! this.form.party_ledger_guid) {
                            return this.outstandingBills;
                        }

                        return this.outstandingBills.filter((b) => b.ledger_guid === this.form.party_ledger_guid);
                    },

                    itemsTotals() {
                        let taxable = 0;
                        let tax = 0;

                        this.form.lines.forEach((line) => {
                            const t = this.lineTaxable(line);
                            taxable += t;
                            tax += this.isStockJournal ? 0 : (t * (Number(line.gst_rate || 0) / 100));
                        });

                        return {
                            taxable,
                            tax,
                            grand: taxable + tax,
                        };
                    },
                },

                methods: {
                    onEntityTypeChanged() {
                        if (this.isStockJournal && this.form.lines.length === 0) {
                            this.form.lines = [
                                { stock_item_guid: '', stock_item_name: '', godown_name: '', direction: 'out', unit: 'NOS', qty: 1, rate: 0, discount_pct: 0, hsn_code: '', gst_rate: 0 },
                                { stock_item_guid: '', stock_item_name: '', godown_name: '', direction: 'in', unit: 'NOS', qty: 1, rate: 0, discount_pct: 0, hsn_code: '', gst_rate: 0 },
                            ];
                        }
                    },

                    prefillMasterForAlter() {
                        if (this.form.entity_type === 'ledger') {
                            const match = this.ledgers.find((l) => l.tally_guid === this.form.target_tally_guid);

                            if (match) {
                                this.form.master_name = match.name || '';
                                this.form.parent_group = match.parent_group || 'Sundry Debtors';
                                this.form.party_gstin = match.gstin || '';
                                this.form.state_name = match.state_name || '';
                                this.form.mobile = match.mobile || '';
                                this.form.email = match.email || '';
                                this.form.address_text = match.address_text || '';
                            }
                        } else if (this.form.entity_type === 'stock_item') {
                            const match = this.stockItems.find((s) => s.tally_guid === this.form.target_tally_guid);

                            if (match) {
                                this.form.master_name = match.name || '';
                                this.form.parent_group = match.stock_group_name || 'Primary';
                                this.form.base_unit = match.base_unit || 'NOS';
                                this.form.part_no = match.part_no || '';
                                this.form.hsn_code = match.hsn_code || '';
                                this.form.gst_rate = Number(match.gst_rate || 0);
                            }
                        }
                    },

                    syncPartyDetails() {
                        const match = this.ledgers.find((item) => item.tally_guid === this.form.party_ledger_guid);

                        if (match) {
                            this.form.party_name = match.name;
                            this.form.party_gstin = match.gstin || '';
                            this.form.place_of_supply = match.state_name || '';

                            if (this.form.ledger_entries.length > 0 && ! this.form.ledger_entries[0].ledger_guid) {
                                this.form.ledger_entries[0].ledger_guid = match.tally_guid;
                                this.form.ledger_entries[0].ledger_name = match.name;
                            }
                        }
                    },

                    syncStockLine(line) {
                        const match = this.stockItems.find((item) => item.tally_guid === line.stock_item_guid);

                        if (match) {
                            line.stock_item_name = match.name;
                            line.unit = match.base_unit || 'NOS';
                            line.hsn_code = match.hsn_code || '';
                            line.gst_rate = this.isNonGstBook ? 0 : Number(match.gst_rate || 0);

                            const defaultRate = Number(match.standard_price || match.closing_rate || 0);

                            if (! line.rate && defaultRate > 0) {
                                line.rate = defaultRate;
                            }
                        }
                    },

                    addInventoryLine(direction = '') {
                        this.form.lines.push({
                            stock_item_guid: '',
                            stock_item_name: '',
                            godown_name: '',
                            direction: direction || (this.isStockJournal ? 'in' : ''),
                            unit: 'NOS',
                            qty: 1,
                            rate: 0,
                            discount_pct: 0,
                            hsn_code: '',
                            gst_rate: (this.isStockJournal || this.isNonGstBook) ? 0 : 18,
                        });
                    },

                    removeInventoryLine(idx) {
                        this.form.lines.splice(idx, 1);
                    },

                    lineTaxable(line) {
                        const gross = Math.max(0, Number(line.qty || 0)) * Math.max(0, Number(line.rate || 0));
                        const disc = Math.min(100, Math.max(0, Number(line.discount_pct || 0)));

                        return gross * (1 - disc / 100);
                    },

                    lineGrandTotal(line) {
                        const taxable = this.lineTaxable(line);

                        return taxable + (taxable * (Math.max(0, Number(line.gst_rate || 0)) / 100));
                    },

                    formatMoney(value) {
                        return Number(value || 0).toFixed(2);
                    },

                    addBillAllocation() {
                        this.form.bill_allocations.push({
                            bill_type: 'Agst Ref',
                            name: '',
                            amount: 0,
                        });
                    },

                    removeBillAllocation(idx) {
                        this.form.bill_allocations.splice(idx, 1);
                    },

                    prefillBillAmount(alloc) {
                        const match = this.partyBills.find((b) => b.bill_name === alloc.name);

                        if (match && (! alloc.amount || alloc.amount <= 0)) {
                            alloc.amount = Number(Math.abs(Number(match.pending_amount || 0)).toFixed(2));
                        }
                    },

                    syncRowLedger(row) {
                        const match = this.ledgers.find((item) => item.tally_guid === row.ledger_guid);

                        if (match) {
                            row.ledger_name = match.name;
                        }
                    },

                    addLedgerRow() {
                        this.form.ledger_entries.push({
                            ledger_guid: '',
                            ledger_name: '',
                            polarity: 'cr',
                            amount: 0,
                            is_party_ledger: false,
                        });
                    },

                    removeLedgerRow(idx) {
                        this.form.ledger_entries.splice(idx, 1);
                    },

                    buildRequestBody() {
                        const body = {
                            company_id: this.companyId,
                            entity_type: this.form.entity_type,
                            tally_action: this.form.tally_action,
                            target_tally_guid: this.form.target_tally_guid || null,
                            posting_mode: this.form.posting_mode,
                            voucher_date: this.form.voucher_date,
                            reference_no: this.form.reference_no,
                            reference_date: this.form.reference_date || null,
                            party_ledger_guid: this.form.party_ledger_guid,
                            party_name: this.form.party_name,
                            party_gstin: this.form.party_gstin,
                            gstin: this.form.party_gstin,
                            place_of_supply: this.form.place_of_supply,
                            state_name: this.form.state_name || this.form.place_of_supply,
                            cost_centre_name: this.form.cost_centre_name,
                            narration: this.form.narration,
                            master_name: this.form.master_name,
                            parent_group: this.form.parent_group,
                            gst_registration_type: this.form.gst_registration_type,
                            pincode: this.form.pincode,
                            mobile: this.form.mobile,
                            email: this.form.email,
                            address_text: this.form.address_text,
                            credit_days: this.form.credit_days,
                            opening_balance: this.form.opening_balance,
                            is_bill_wise_on: this.form.is_bill_wise_on,
                            base_unit: this.form.base_unit,
                            part_no: this.form.part_no,
                            hsn_code: this.form.hsn_code,
                            gst_rate: this.form.gst_rate,
                            gst_type_of_supply: this.form.gst_type_of_supply,
                            taxability: this.form.taxability,
                            opening_qty: this.form.opening_qty,
                            opening_rate: this.form.opening_rate,
                        };

                        if (this.isCnDn) {
                            body.original_invoice_no = this.form.original_invoice_no;
                            body.original_invoice_date = this.form.original_invoice_date || null;
                            body.gst_reason = this.form.gst_reason;
                        }

                        if (! this.isMasterMode) {
                            const validLines = this.form.lines
                                .filter((line) => line.stock_item_name || line.stock_item_guid)
                                .map((line) => ({
                                    stock_item_guid: line.stock_item_guid || null,
                                    stock_item_name: line.stock_item_name,
                                    godown_name: line.godown_name || null,
                                    direction: this.isStockJournal ? (line.direction || 'in') : null,
                                    unit: line.unit || 'NOS',
                                    qty: Number(line.qty || 0),
                                    rate: Number(line.rate || 0),
                                    discount_pct: Number(line.discount_pct || 0),
                                    hsn_code: line.hsn_code || null,
                                    gst_rate: Number(line.gst_rate || 0),
                                }));

                            if (validLines.length > 0) {
                                body.lines = validLines;
                            }

                            const manualLedgers = this.form.ledger_entries
                                .filter((row) => row.ledger_name && Number(row.amount || 0) > 0)
                                .map((row) => {
                                    const absPaise = Math.round(Math.abs(Number(row.amount || 0)) * 100);
                                    const isDebit = row.polarity === 'dr';

                                    return {
                                        ledger_guid: row.ledger_guid || null,
                                        ledger_name: row.ledger_name,
                                        is_party_ledger: Boolean(row.is_party_ledger),
                                        is_debit: isDebit,
                                        signed_amount_paise: isDebit ? -absPaise : absPaise,
                                    };
                                });

                            if (! this.isStockJournal && (manualLedgers.length > 0 || validLines.length === 0)) {
                                body.ledger_entries = manualLedgers;
                            }

                            const validBills = this.form.bill_allocations
                                .filter((a) => a.name && Number(a.amount || 0) > 0)
                                .map((a) => ({
                                    name: a.name,
                                    bill_type: a.bill_type || 'Agst Ref',
                                    amount: Number(a.amount || 0),
                                }));

                            if (validBills.length > 0) {
                                body.bill_allocations = validBills;
                            }

                            if (this.form.bank_allocation.payment_mode) {
                                body.bank_allocations = [{
                                    payment_mode: this.form.bank_allocation.payment_mode,
                                    bank_ledger_name: this.form.bank_allocation.bank_ledger_name || null,
                                    instrument_number: this.form.bank_allocation.instrument_number || null,
                                    instrument_date: this.form.bank_allocation.instrument_date || this.form.voucher_date,
                                    amount: Number(this.form.bank_allocation.amount || 0),
                                }];
                            }
                        }

                        return body;
                    },

                    async runPreview() {
                        this.busy = true;
                        this.errorMessage = '';
                        this.successMessage = '';

                        try {
                            const response = await fetch(this.previewUrl, {
                                method: 'POST',
                                headers: {
                                    'Content-Type': 'application/json',
                                    'Accept': 'application/json',
                                    'X-CSRF-TOKEN': this.csrfToken,
                                },
                                body: JSON.stringify(this.buildRequestBody()),
                            });

                            const json = await response.json();

                            if (! response.ok) {
                                this.errorMessage = json.message || 'Validation failed.';
                                this.preview = null;
                            } else {
                                this.preview = json.preview;
                            }
                        } catch (error) {
                            this.errorMessage = 'Network error while running dry-run preview.';
                        } finally {
                            this.busy = false;
                        }
                    },

                    async submitOutbox() {
                        this.busy = true;
                        this.errorMessage = '';
                        this.successMessage = '';

                        try {
                            const response = await fetch(this.storeUrl, {
                                method: 'POST',
                                headers: {
                                    'Content-Type': 'application/json',
                                    'Accept': 'application/json',
                                    'X-CSRF-TOKEN': this.csrfToken,
                                },
                                body: JSON.stringify(this.buildRequestBody()),
                            });

                            const json = await response.json();

                            if (! response.ok) {
                                this.errorMessage = json.message || 'Failed to queue outbox job.';
                            } else {
                                this.successMessage = json.message || 'Queued safely.';
                            }
                        } catch (error) {
                            this.errorMessage = 'Network error while submitting to outbox.';
                        } finally {
                            this.busy = false;
                        }
                    },
                },
            });
        </script>
    @endPushOnce
</x-admin::layouts>
