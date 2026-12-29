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
            initial-type="{{ $selectedType }}"
            default-date="{{ $defaultDate }}"
            preview-url="{{ route('admin.tally_sync.vouchers.preview') }}"
            store-url="{{ route('admin.tally_sync.vouchers.store') }}"
            csrf-token="{{ csrf_token() }}"
            :ledgers='@json($ledgers)'
            :stock-items='@json($stockItems)'
            :godowns='@json($godowns)'
            :voucher-types='@json($voucherTypes)'
        ></v-opentally-voucher-composer>
    @endif

    @pushOnce('scripts')
        <script
            type="text/x-template"
            id="v-opentally-voucher-composer-template"
        >
            <div class="grid grid-cols-1 gap-5 lg:grid-cols-3">
                <div class="box-shadow rounded-xl bg-white p-5 dark:bg-gray-900 lg:col-span-2">
                    <div class="mb-4 grid grid-cols-1 gap-3 sm:grid-cols-3">
                        <div>
                            <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Entry Type</label>
                            <select
                                v-model="form.entity_type"
                                class="min-h-[40px] w-full rounded-lg border border-gray-300 bg-white px-3 text-xs font-semibold dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100"
                            >
                                <optgroup label="14 Tally Voucher Types">
                                    <option v-for="vt in voucherTypes" :key="vt" :value="vt">@{{ vt.replace(/_/g, ' ').toUpperCase() }}</option>
                                </optgroup>
                                <optgroup label="Masters">
                                    <option value="ledger">CREATE PARTY / GENERAL LEDGER</option>
                                    <option value="stock_item">CREATE STOCK ITEM</option>
                                </optgroup>
                            </select>
                        </div>

                        <div v-if="! isMasterMode">
                            <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Voucher Date</label>
                            <input
                                type="date"
                                v-model="form.voucher_date"
                                class="min-h-[40px] w-full rounded-lg border border-gray-300 bg-white px-3 text-xs dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100"
                            />
                        </div>

                        <div v-if="! isMasterMode">
                            <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Posting Mode</label>
                            <select
                                v-model="form.posting_mode"
                                :disabled="form.entity_type === 'quotation'"
                                class="min-h-[40px] w-full rounded-lg border border-gray-300 bg-white px-3 text-xs font-semibold dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100"
                            >
                                <option value="optional">Optional / Draft (Safe — Ctrl+L in Tally)</option>
                                <option value="regular">Regular (Direct to Tally Books)</option>
                            </select>
                        </div>
                    </div>

                    <div v-if="isMasterMode" class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div>
                            <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Master Name</label>
                            <input
                                type="text"
                                v-model="form.master_name"
                                class="min-h-[40px] w-full rounded-lg border border-gray-300 bg-white px-3 text-xs dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100"
                            />
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Parent Group</label>
                            <input
                                type="text"
                                v-model="form.parent_group"
                                :placeholder="form.entity_type === 'ledger' ? 'Sundry Debtors' : 'Primary'"
                                class="min-h-[40px] w-full rounded-lg border border-gray-300 bg-white px-3 text-xs dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100"
                            />
                        </div>
                        <div v-if="form.entity_type === 'ledger'">
                            <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Party GSTIN</label>
                            <input
                                type="text"
                                v-model="form.party_gstin"
                                class="min-h-[40px] w-full rounded-lg border border-gray-300 bg-white px-3 font-mono text-xs uppercase dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100"
                            />
                        </div>
                        <div v-if="form.entity_type === 'ledger'">
                            <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Mobile</label>
                            <input
                                type="text"
                                v-model="form.mobile"
                                class="min-h-[40px] w-full rounded-lg border border-gray-300 bg-white px-3 text-xs dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100"
                            />
                        </div>
                        <div v-if="form.entity_type === 'stock_item'">
                            <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">HSN Code</label>
                            <input
                                type="text"
                                v-model="form.hsn_code"
                                class="min-h-[40px] w-full rounded-lg border border-gray-300 bg-white px-3 font-mono text-xs dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100"
                            />
                        </div>
                        <div v-if="form.entity_type === 'stock_item'">
                            <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">GST Rate %</label>
                            <input
                                type="number"
                                step="0.01"
                                v-model="form.gst_rate"
                                class="min-h-[40px] w-full rounded-lg border border-gray-300 bg-white px-3 text-xs dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100"
                            />
                        </div>
                    </div>

                    <div v-else class="space-y-4">
                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                            <div>
                                <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Party Ledger (Synced)</label>
                                <select
                                    v-model="form.party_ledger_guid"
                                    @change="syncPartyDetails"
                                    class="min-h-[40px] w-full rounded-lg border border-gray-300 bg-white px-3 text-xs dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100"
                                >
                                    <option value="">Select synced ledger</option>
                                    <option v-for="l in ledgers" :key="l.tally_guid" :value="l.tally_guid">@{{ l.name }}</option>
                                </select>
                            </div>
                            <div>
                                <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Party GSTIN</label>
                                <input
                                    type="text"
                                    v-model="form.party_gstin"
                                    placeholder="URP or 15-char GSTIN"
                                    class="min-h-[40px] w-full rounded-lg border border-gray-300 bg-white px-3 font-mono text-xs uppercase dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100"
                                />
                            </div>
                            <div>
                                <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Reference / Order No.</label>
                                <input
                                    type="text"
                                    v-model="form.reference_no"
                                    class="min-h-[40px] w-full rounded-lg border border-gray-300 bg-white px-3 text-xs dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100"
                                />
                            </div>
                        </div>

                        <div>
                            <div class="mb-2 flex items-center justify-between">
                                <h3 class="text-xs font-bold uppercase text-gray-600 dark:text-gray-300">Dr / Cr Accounting Entries (Zero-Sum Checked)</h3>
                                <button
                                    type="button"
                                    @click="addLedgerRow"
                                    class="secondary-button min-h-[32px] text-[11px]!"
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
                                        class="min-h-[36px] rounded border border-gray-300 bg-white px-2 text-xs dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 sm:col-span-5"
                                    >
                                        <option value="">Select synced ledger</option>
                                        <option v-for="l in ledgers" :key="l.tally_guid" :value="l.tally_guid">@{{ l.name }}</option>
                                    </select>
                                    <select
                                        v-model="row.polarity"
                                        class="min-h-[36px] rounded border border-gray-300 bg-white px-2 text-xs font-bold dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 sm:col-span-2"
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
                                        class="min-h-[36px] rounded border border-gray-300 bg-white px-2 font-mono text-xs dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 sm:col-span-4"
                                    />
                                    <button
                                        type="button"
                                        @click="removeLedgerRow(idx)"
                                        class="min-h-[36px] rounded bg-rose-50 px-2 text-xs font-bold text-rose-700 sm:col-span-1"
                                    >
                                        &times;
                                    </button>
                                </div>
                            </div>
                        </div>

                        <div>
                            <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Narration</label>
                            <textarea
                                v-model="form.narration"
                                rows="2"
                                class="w-full rounded-lg border border-gray-300 bg-white p-2.5 text-xs dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100"
                            ></textarea>
                        </div>
                    </div>

                    <div class="mt-5 flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            @click="runPreview"
                            :disabled="busy"
                            class="secondary-button min-h-[42px] text-xs!"
                        >
                            @tallyLang('tally_sync::app.vouchers.preview-impact')
                        </button>
                        <button
                            type="button"
                            @click="submitOutbox"
                            :disabled="busy"
                            class="primary-button min-h-[42px] text-xs!"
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

                <div class="box-shadow rounded-xl bg-white p-5 dark:bg-gray-900">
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
                                class="flex justify-between border-b border-gray-100 py-1 dark:border-gray-800"
                            >
                                <span>@{{ line.ledger_name }}</span>
                                <span class="font-mono font-bold">@{{ line.display }}</span>
                            </div>
                        </div>

                        <div v-if="preview.credit_lines && preview.credit_lines.length">
                            <div class="mb-1 font-bold text-gray-500">CREDIT (Cr)</div>
                            <div
                                v-for="(line, i) in preview.credit_lines"
                                :key="'c'+i"
                                class="flex justify-between border-b border-gray-100 py-1 dark:border-gray-800"
                            >
                                <span>@{{ line.ledger_name }}</span>
                                <span class="font-mono font-bold">@{{ line.display }}</span>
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
                    initialType: { type: String, default: 'sales' },
                    defaultDate: { type: String, required: true },
                    previewUrl: { type: String, required: true },
                    storeUrl: { type: String, required: true },
                    csrfToken: { type: String, required: true },
                    ledgers: { type: Array, default: () => [] },
                    stockItems: { type: Array, default: () => [] },
                    godowns: { type: Array, default: () => [] },
                    voucherTypes: { type: Array, default: () => [] },
                },

                data() {
                    return {
                        busy: false,
                        errorMessage: '',
                        successMessage: '',
                        preview: null,
                        form: {
                            entity_type: this.initialType,
                            posting_mode: 'optional',
                            voucher_date: this.defaultDate,
                            reference_no: '',
                            party_ledger_guid: '',
                            party_name: '',
                            party_gstin: '',
                            place_of_supply: '',
                            narration: '',
                            master_name: '',
                            parent_group: '',
                            mobile: '',
                            hsn_code: '',
                            gst_rate: 18,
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
                },

                methods: {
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
                            posting_mode: this.form.posting_mode,
                            voucher_date: this.form.voucher_date,
                            reference_no: this.form.reference_no,
                            party_ledger_guid: this.form.party_ledger_guid,
                            party_name: this.form.party_name,
                            party_gstin: this.form.party_gstin,
                            place_of_supply: this.form.place_of_supply,
                            narration: this.form.narration,
                            master_name: this.form.master_name,
                            parent_group: this.form.parent_group,
                            mobile: this.form.mobile,
                            hsn_code: this.form.hsn_code,
                            gst_rate: this.form.gst_rate,
                        };

                        if (! this.isMasterMode) {
                            body.ledger_entries = this.form.ledger_entries
                                .filter((row) => row.ledger_name)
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
