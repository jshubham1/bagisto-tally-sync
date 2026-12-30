<x-admin::layouts>
    <x-slot:title>
        @tallyLang('tally_sync::app.setup.title')
    </x-slot>

    @include('tally_sync::admin.partials.header', [
        'pageTitle' => tally_t('tally_sync::app.setup.title'),
        'pageSubtitle' => tally_t('tally_sync::app.setup.subtitle'),
    ])

    <div class="mb-5 grid grid-cols-1 gap-4 lg:grid-cols-2">
        <div class="box-shadow min-w-0 rounded-xl bg-white p-4 dark:bg-gray-900 sm:p-5">
            <h2 class="text-sm font-bold text-gray-900 dark:text-white">
                1. @tallyLang('tally_sync::app.setup.download-bridge')
            </h2>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                Zero code or TDL files installed inside TallyPrime / Tally.ERP 9. Outbound HTTPS only.
            </p>

            <div class="mt-4 flex flex-wrap items-center gap-2">
                <a
                    href="{{ $downloadUrl }}"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="primary-button inline-flex min-h-[44px] items-center text-xs! md:min-h-[38px]"
                >
                    @tallyLang('tally_sync::app.setup.download-bridge')
                </a>

                <form
                    method="POST"
                    action="{{ route('admin.tally_sync.setup.pair_code') }}"
                    class="flex w-full flex-wrap items-center gap-2 sm:w-auto"
                >
                    @csrf
                    <input
                        type="text"
                        name="agent_label"
                        placeholder="Shop Counter PC"
                        class="min-h-[44px] w-full min-w-0 flex-1 rounded-lg border border-gray-300 bg-white px-3 text-base sm:w-auto dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                    />
                    <button
                        type="submit"
                        class="secondary-button min-h-[44px] w-full text-xs! sm:w-auto md:min-h-[38px]"
                    >
                        @tallyLang('tally_sync::app.setup.generate-code')
                    </button>
                </form>
            </div>

            @if ($latestPairing)
                <div class="mt-4 rounded-xl border border-blue-200 bg-blue-50 p-4 dark:border-blue-900 dark:bg-blue-950/40">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <span class="font-mono text-2xl font-extrabold tracking-widest text-blue-900 dark:text-blue-200">
                            {{ $latestPairing['code'] }}
                        </span>
                        <span class="text-xs font-semibold text-blue-700 dark:text-blue-300">
                            Expires: {{ $latestPairing['expires_at'] }}
                        </span>
                    </div>

                    <div class="mt-3 flex flex-wrap items-center gap-2">
                        <a
                            href="{{ $latestPairing['deep_link'] }}"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="primary-button inline-flex min-h-[44px] w-full items-center justify-center text-xs! sm:w-auto md:min-h-[38px]"
                        >
                            @tallyLang('tally_sync::app.setup.connect-local')
                        </a>
                        <input
                            type="text"
                            readonly
                            value="{{ $latestPairing['pair_string'] }}"
                            class="min-h-[44px] w-full min-w-0 max-w-full flex-1 rounded-lg border border-blue-300 bg-white px-3 font-mono text-base text-gray-800 sm:w-auto dark:border-blue-800 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                        />
                    </div>
                </div>
            @endif
        </div>

        <div class="box-shadow min-w-0 rounded-xl bg-white p-4 dark:bg-gray-900 sm:p-5">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-sm font-bold text-gray-900 dark:text-white">
                    2. @tallyLang('tally_sync::app.setup.diagnostics-title')
                </h2>
                @if ($activeCompany)
                    <div class="flex flex-wrap items-center gap-2">
                        <form method="POST" action="{{ route('admin.tally_sync.setup.force_sync') }}">
                            @csrf
                            <input type="hidden" name="action" value="sync" />
                            <button type="submit" class="secondary-button min-h-[44px] text-xs! md:min-h-[38px]">
                                @tallyLang('tally_sync::app.setup.force-sync')
                            </button>
                        </form>
                        <form method="POST" action="{{ route('admin.tally_sync.setup.force_sync') }}">
                            @csrf
                            <input type="hidden" name="action" value="reports" />
                            <button type="submit" class="secondary-button min-h-[44px] text-xs! md:min-h-[38px]">
                                @tallyLang('tally_sync::app.reports.refresh-now')
                            </button>
                        </form>
                    </div>
                @endif
            </div>

            <div class="mt-4 space-y-3">
                @forelse ($agents as $agent)
                    @php
                        $diag = is_array($agent->diagnostics_json) ? $agent->diagnostics_json : [];
                        $agentCompanies = $accessibleCompanies->filter(static fn ($co): bool => (int) $co->tally_agent_id === (int) $agent->id)->values();
                        $agentPorts = $agentCompanies
                            ->map(static fn ($co): ?int => $co->sourcePort())
                            ->filter()
                            ->unique()
                            ->sort()
                            ->values()
                            ->all();
                        $portDisplay = $agentPorts !== []
                            ? implode(', ', array_map(static fn (int $p): string => tally_t('tally_sync::app.books.port', ['port' => $p]), $agentPorts))
                            : (($diag['port_ok'] ?? false) ? 'OK' : 'CHECK');
                    @endphp
                    <div class="rounded-xl border border-gray-200 p-3 dark:border-gray-800">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="min-w-0">
                                <div class="text-xs font-bold text-gray-900 dark:text-white">
                                    {{ $agent->name }} <span class="font-mono text-gray-500">({{ $agent->machine_name }})</span>
                                </div>
                                <div class="text-[11px] text-gray-500">
                                    v{{ $agent->agent_version }} &middot; {{ $agent->tally_app_name ?? 'Tally' }} {{ $agent->tally_version ?? '' }}
                                    @if ($agent->is_educational_mode)
                                        <span class="ml-1 rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-bold text-amber-800">EDU MODE</span>
                                    @endif
                                </div>
                            </div>
                            <span class="{{ $agent->status === 'online' ? 'label-active' : ($agent->status === 'revoked' ? 'label-canceled' : 'label-pending') }}">
                                {{ strtoupper((string) $agent->status) }}
                            </span>
                        </div>

                        <div class="mt-3 grid grid-cols-2 gap-2 text-[11px] sm:grid-cols-4">
                            <div class="rounded-lg bg-gray-50 p-2 dark:bg-gray-800">
                                <div class="text-gray-500">@tallyLang('tally_sync::app.setup.diag-cloud')</div>
                                <div class="font-bold">{{ ($diag['cloud_ok'] ?? ($agent->status === 'online')) ? 'OK' : 'CHECK' }}</div>
                            </div>
                            <div class="rounded-lg bg-gray-50 p-2 dark:bg-gray-800">
                                <div class="text-gray-500">@tallyLang('tally_sync::app.setup.diag-tally')</div>
                                <div class="font-bold">{{ ($diag['tally_running'] ?? false) ? 'OK' : 'IDLE' }}</div>
                            </div>
                            <div class="rounded-lg bg-gray-50 p-2 dark:bg-gray-800">
                                <div class="text-gray-500">@tallyLang('tally_sync::app.books.connected-port')</div>
                                <div class="font-mono font-bold">{{ $portDisplay }}</div>
                            </div>
                            <div class="rounded-lg bg-gray-50 p-2 dark:bg-gray-800">
                                <div class="text-gray-500">@tallyLang('tally_sync::app.setup.diag-company')</div>
                                <div class="font-bold">{{ ($diag['company_loaded'] ?? false) ? 'LOADED' : 'WAIT' }}</div>
                            </div>
                        </div>

                        @if ($agentCompanies->isNotEmpty())
                            <div class="mt-2.5 flex flex-wrap items-center gap-1.5">
                                @foreach ($agentCompanies as $agentCo)
                                    @php
                                        $coNonGst = $agentCo->isNonGstBook();
                                        $coPort = $agentCo->sourcePort();
                                        $coLabel = $agentCo->sourceLabel();
                                    @endphp
                                    <span class="inline-flex flex-wrap items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-[11px] font-semibold {{ $coNonGst ? 'border-amber-300 bg-amber-50 text-amber-900 dark:border-amber-700 dark:bg-amber-950/60 dark:text-amber-200' : 'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-900/60 dark:bg-emerald-950/50 dark:text-emerald-200' }}">
                                        <span class="font-bold">{{ $agentCo->name }}</span>
                                        <span>&middot; {{ $coNonGst ? tally_t('tally_sync::app.books.non-gst-badge') : tally_t('tally_sync::app.books.gst-badge') }}</span>
                                        @if ($coPort)
                                            <span class="font-mono">&middot; @tallyLang('tally_sync::app.books.port', ['port' => $coPort])</span>
                                        @endif
                                        @if ($coLabel)
                                            <span class="opacity-75">({{ $coLabel }})</span>
                                        @endif
                                    </span>
                                @endforeach
                            </div>
                        @endif

                        @if ($isSuperAdmin)
                            <div class="mt-3 flex flex-wrap items-center gap-2 border-t border-gray-100 pt-2.5 dark:border-gray-800">
                                <form method="POST" action="{{ route('admin.tally_sync.setup.rotate_token', $agent->id) }}">
                                    @csrf
                                    <button type="submit" class="secondary-button min-h-[44px] text-xs! md:min-h-[36px]">
                                        @tallyLang('tally_sync::app.setup.rotate-token')
                                    </button>
                                </form>
                                <form method="POST" action="{{ route('admin.tally_sync.setup.revoke_agent', $agent->id) }}">
                                    @csrf
                                    <button type="submit" class="inline-flex min-h-[44px] cursor-pointer items-center rounded-lg border border-rose-300 bg-rose-50 px-3 text-xs font-bold text-rose-700 hover:bg-rose-100 md:min-h-[36px]">
                                        @tallyLang('tally_sync::app.setup.revoke-agent')
                                    </button>
                                </form>
                            </div>
                        @endif
                    </div>
                @empty
                    <p class="text-xs text-gray-500">No connectors paired yet.</p>
                @endforelse
            </div>
        </div>
    </div>

    @if ($activeCompany)
        <form
            method="POST"
            action="{{ route('admin.tally_sync.setup.policy') }}"
            class="box-shadow mb-5 rounded-xl bg-white p-4 dark:bg-gray-900 sm:p-5"
        >
            @csrf
            <input type="hidden" name="company_id" value="{{ $activeCompany->id }}" />

            <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
                <div class="flex flex-wrap items-center gap-2">
                    <h2 class="text-sm font-bold text-gray-900 dark:text-white">
                        3. @tallyLang('tally_sync::app.setup.power-settings') ({{ $activeCompany->name }})
                    </h2>
                    <span class="inline-flex items-center gap-1 rounded-full border px-2.5 py-0.5 text-[11px] font-bold {{ ! empty($isNonGstBook) ? 'border-amber-300 bg-amber-50 text-amber-900 dark:border-amber-700 dark:bg-amber-950/60 dark:text-amber-200' : 'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-900/60 dark:bg-emerald-950/50 dark:text-emerald-200' }}">
                        @if (! empty($isNonGstBook))
                            @tallyLang('tally_sync::app.books.non-gst-badge')
                        @else
                            @tallyLang('tally_sync::app.books.gst-badge')
                        @endif
                        @if (! empty($sourcePort))
                            <span class="font-mono">&middot; @tallyLang('tally_sync::app.books.port', ['port' => $sourcePort])</span>
                        @endif
                    </span>
                </div>
                <button type="submit" class="primary-button min-h-[44px] text-xs! md:min-h-[38px]">
                    @tallyLang('tally_sync::app.common.save')
                </button>
            </div>

            <div class="mb-4 grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-5">
                <div class="min-w-0">
                    <label class="mb-1 block text-[11px] font-bold uppercase text-gray-500">@tallyLang('tally_sync::app.books.book-type-label')</label>
                    <select
                        name="book_mode"
                        class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base font-semibold dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                    >
                        <option value="auto" @selected(($companySettings['book_mode'] ?? 'auto') === 'auto')>@tallyLang('tally_sync::app.books.book-type-auto')</option>
                        <option value="gst" @selected(($companySettings['book_mode'] ?? 'auto') === 'gst')>@tallyLang('tally_sync::app.books.book-type-gst')</option>
                        <option value="non_gst" @selected(($companySettings['book_mode'] ?? 'auto') === 'non_gst')>@tallyLang('tally_sync::app.books.book-type-non-gst')</option>
                    </select>
                </div>
                <div class="min-w-0">
                    <label class="mb-1 block text-[11px] font-bold uppercase text-gray-500">Min Writable Date (GST Lock)</label>
                    <input
                        type="date"
                        name="min_writable_date"
                        value="{{ $activeCompany->min_writable_date?->format('Y-m-d') }}"
                        class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                    />
                </div>
                <div class="min-w-0">
                    <label class="mb-1 block text-[11px] font-bold uppercase text-gray-500">UPI VPA (Dynamic Invoice QR)</label>
                    <input
                        type="text"
                        name="upi_vpa"
                        value="{{ $companySettings['upi_vpa'] ?? '' }}"
                        placeholder="merchant@upi"
                        class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                    />
                </div>
                <div class="min-w-0">
                    <label class="mb-1 block text-[11px] font-bold uppercase text-gray-500">Maker-Checker Threshold (Paise)</label>
                    <input
                        type="number"
                        min="0"
                        name="require_two_step_approval_above_paise"
                        value="{{ (int) ($writePolicy['require_two_step_approval_above_paise'] ?? 0) }}"
                        class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                    />
                </div>
                <div class="flex items-end">
                    <label class="inline-flex min-h-[44px] w-full cursor-pointer items-center gap-2 rounded-lg border border-amber-300 bg-amber-50 px-3 text-xs font-bold text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-200 md:min-h-[38px]">
                        <input type="hidden" name="is_sandbox" value="0" />
                        <input
                            type="checkbox"
                            name="is_sandbox"
                            value="1"
                            class="h-5 w-5 rounded border-amber-400"
                            @checked($activeCompany->is_sandbox)
                        />
                        <span>Sandbox Test Company Mode</span>
                    </label>
                </div>
            </div>

            <div class="mb-4 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                @foreach ([
                    'default_sales_ledger_guid' => 'Default Sales Ledger',
                    'default_purchase_ledger_guid' => 'Default Purchase Ledger',
                    'default_cgst_ledger_guid' => 'Default Output CGST',
                    'default_sgst_ledger_guid' => 'Default Output SGST',
                    'default_igst_ledger_guid' => 'Default Output IGST',
                    'default_bank_ledger_guid' => 'Default Bank / Cash Ledger',
                    'default_round_off_ledger_guid' => 'Default Round Off Ledger',
                ] as $field => $label)
                    <div class="min-w-0">
                        <label class="mb-1 block text-[11px] font-bold text-gray-600 dark:text-gray-300">{{ $label }}</label>
                        <select
                            name="{{ $field }}"
                            class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-2.5 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                        >
                            <option value="">—</option>
                            @foreach ($ledgers as $ledger)
                                <option
                                    value="{{ $ledger->tally_guid }}"
                                    @selected(($companySettings[$field] ?? '') === $ledger->tally_guid)
                                >
                                    {{ $ledger->name }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                @endforeach

                <div class="min-w-0">
                    <label class="mb-1 block text-[11px] font-bold text-gray-600 dark:text-gray-300">Default Godown</label>
                    <select
                        name="default_godown_guid"
                        class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-2.5 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                    >
                        <option value="">—</option>
                        @foreach ($godowns as $godown)
                            <option
                                value="{{ $godown->tally_guid }}"
                                @selected(($companySettings['default_godown_guid'] ?? '') === $godown->tally_guid)
                            >
                                {{ $godown->name }}
                            </option>
                        @endforeach
                    </select>
                </div>
            </div>

            <div class="grid grid-cols-1 gap-2.5 sm:grid-cols-2 md:grid-cols-3 lg:grid-cols-7">
                @foreach ($voucherTypes as $type)
                    <div class="min-w-0 rounded-lg border border-gray-200 p-2.5 dark:border-gray-800">
                        <div class="truncate text-[11px] font-bold text-gray-700 dark:text-gray-200">
                            @tallyLang("tally_sync::app.vouchers.types.{$type}")
                        </div>
                        <select
                            name="voucher_modes[{{ $type }}]"
                            @disabled($type === 'quotation')
                            class="mt-1.5 min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-2 text-base font-semibold dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[36px] md:text-[11px]"
                        >
                            <option value="optional" @selected(($writePolicy['voucher_modes'][$type] ?? 'optional') === 'optional')>Optional (Draft)</option>
                            <option value="regular" @selected(($writePolicy['voucher_modes'][$type] ?? 'optional') === 'regular')>Regular</option>
                        </select>
                    </div>
                @endforeach
            </div>
        </form>

        @if ($isSuperAdmin)
            <div class="mb-5 flex flex-col gap-3 rounded-xl border border-rose-300 bg-rose-50 p-4 dark:border-rose-900 dark:bg-rose-950/40 sm:flex-row sm:items-center sm:justify-between">
                <div class="w-full min-w-0 sm:w-auto sm:flex-1">
                    <div class="text-xs font-extrabold uppercase text-rose-800 dark:text-rose-200">
                        @tallyLang('tally_sync::app.common.super-admin-only') &middot; @tallyLang('tally_sync::app.setup.purge-company')
                    </div>
                    <p class="mt-0.5 text-xs text-rose-700 dark:text-rose-300">
                        Deletes all remote cloud backup blobs and removes company mirror rows atomically.
                    </p>
                </div>
                <form
                    method="POST"
                    action="{{ route('admin.tally_sync.companies.purge', $activeCompany->id) }}"
                    class="w-full sm:w-auto"
                >
                    @csrf
                    @method('DELETE')
                    <button
                        type="submit"
                        class="min-h-[44px] w-full cursor-pointer rounded-lg bg-red-600 px-4 text-xs font-bold text-white hover:bg-red-700 sm:w-auto md:min-h-[38px]"
                    >
                        @tallyLang('tally_sync::app.setup.purge-company')
                    </button>
                </form>
            </div>
        @endif

        <div class="box-shadow rounded-xl bg-white p-4 dark:bg-gray-900">
            <h2 class="mb-3 text-sm font-bold text-gray-900 dark:text-white">
                @tallyLang('tally_sync::app.setup.sync-runs-title')
            </h2>
            <x-admin::datagrid :src="route('admin.tally_sync.setup.sync_runs')" />
        </div>
    @endif
</x-admin::layouts>
