<x-admin::layouts>
    <x-slot:title>
        @tallyLang('tally_sync::app.parties.receivables-tab')
    </x-slot>

    @include('tally_sync::admin.partials.header', [
        'pageTitle' => $billType === 'payable' ? tally_t('tally_sync::app.parties.payables-tab') : tally_t('tally_sync::app.parties.receivables-tab'),
        'pageSubtitle' => 'Customizable overdue ageing slabs with exact On Account residual.',
    ])

    @include('tally_sync::admin.partials.whatsapp-banner')

    @if (! $activeCompany)
        @include('tally_sync::admin.partials.empty-company')
    @else
        <form
            method="GET"
            action="{{ route('admin.tally_sync.receivables.index') }}"
            class="box-shadow mb-5 grid grid-cols-1 gap-3 rounded-xl bg-white p-4 dark:bg-gray-900 sm:grid-cols-2 lg:grid-cols-4"
        >
            <div class="min-w-0">
                <label class="mb-1 block text-[11px] font-bold uppercase text-gray-500">Type</label>
                <select
                    name="bill_type"
                    class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base font-semibold dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                >
                    <option value="receivable" @selected($billType === 'receivable')>Receivables (Debtors)</option>
                    <option value="payable" @selected($billType === 'payable')>Payables (Creditors)</option>
                </select>
            </div>
            <div class="min-w-0">
                <label class="mb-1 block text-[11px] font-bold uppercase text-gray-500">As Of Date</label>
                <input
                    type="date"
                    name="as_of_date"
                    value="{{ $asOfDate }}"
                    class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                />
            </div>
            <div class="min-w-0">
                <label class="mb-1 block text-[11px] font-bold uppercase text-gray-500">Custom Slabs (Days)</label>
                <input
                    type="text"
                    name="slabs"
                    value="{{ $slabsInput }}"
                    placeholder="30,60,90,120"
                    class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 font-mono text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                />
            </div>
            <div class="flex items-end">
                <button type="submit" class="primary-button min-h-[44px] w-full text-xs! md:min-h-[38px]">
                    @tallyLang('tally_sync::app.common.apply')
                </button>
            </div>
        </form>

        @if ($ageing)
            @php
                $displayedParties = $ageingParties ?? ($ageing['parties'] ?? []);
                $allPartiesCount = $totalAgeingParties ?? count($ageing['parties'] ?? []);
                $isPartiesTruncated = ! empty($ageingPartiesTruncated);
                $ageingTotals = is_array($ageing['totals'] ?? null) ? $ageing['totals'] : [];
                $ageingTotalBuckets = is_array($ageingTotals['buckets'] ?? null) ? $ageingTotals['buckets'] : [];
            @endphp
            <div class="box-shadow mb-5 rounded-xl bg-white p-4 dark:bg-gray-900">
                <form method="POST" action="{{ route('admin.tally_sync.reminders.send') }}">
                    @csrf
                    <input type="hidden" name="locale" value="{{ $uiLocale }}" />

                    <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                        <h2 class="text-sm font-bold text-gray-900 dark:text-white">
                            Ageing Matrix ({{ number_format($allPartiesCount) }} Parties)
                        </h2>
                        @if ($billType === 'receivable' && bouncer()->hasPermission('tally_sync.reminders'))
                            <div class="flex flex-wrap items-center gap-2">
                                <select
                                    name="channel"
                                    class="min-h-[44px] w-full min-w-0 rounded-lg border border-gray-300 bg-white px-3 text-base sm:w-auto dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                >
                                    <option value="whatsapp_wa_me">WhatsApp (wa.me)</option>
                                    <option value="whatsapp_cloud">WhatsApp Cloud API</option>
                                    <option value="email">Email</option>
                                    <option value="sms">SMS</option>
                                </select>
                                <button
                                    type="submit"
                                    class="inline-flex min-h-[44px] w-full cursor-pointer items-center justify-center rounded-lg bg-emerald-600 px-4 text-xs font-bold text-white hover:bg-emerald-700 sm:w-auto md:min-h-[38px]"
                                >
                                    @tallyLang('tally_sync::app.ageing.send-reminder') (Selected)
                                </button>
                            </div>
                        @endif
                    </div>

                    @if ($isPartiesTruncated)
                        <div class="mb-3 flex flex-wrap items-center justify-between gap-2 rounded-lg border border-blue-200 bg-blue-50 px-3.5 py-2.5 text-xs text-blue-900 dark:border-blue-900 dark:bg-blue-950/50 dark:text-blue-200">
                            <span class="min-w-0 font-medium">
                                {{ tally_t('tally_sync::app.parties.ageing-top-parties-notice', ['shown' => number_format(count($displayedParties)), 'total' => number_format($allPartiesCount)]) }}
                            </span>
                            @if (! empty($showAllPartiesUrl))
                                <a
                                    href="{{ $showAllPartiesUrl }}"
                                    class="inline-flex min-h-[36px] shrink-0 items-center rounded-md border border-blue-300 bg-white px-2.5 text-[11px] font-semibold text-blue-800 hover:bg-blue-100 dark:border-blue-800 dark:bg-gray-900 dark:text-blue-200 md:min-h-[28px]"
                                >
                                    {{ tally_t('tally_sync::app.reports.show-all-rows', ['total' => number_format($allPartiesCount)]) }}
                                </a>
                            @endif
                        </div>
                    @endif

                    <div class="max-w-full overflow-x-auto">
                        <table class="w-full min-w-[900px] border-collapse text-left text-xs">
                            <thead>
                                <tr class="border-b border-gray-200 text-gray-500 dark:border-gray-800">
                                    @if ($billType === 'receivable')
                                        <th class="w-10 py-2 pr-2"></th>
                                    @endif
                                    <th class="py-2 pr-3">Party</th>
                                    <th class="py-2 pr-3 text-right">{{ \OpenTally\BagistoTallySync\Services\AgeingService::formatSlabLabel('not_due') }}</th>
                                    @foreach ($ageing['slabs'] as $slab)
                                        <th class="py-2 pr-3 text-right">{{ \OpenTally\BagistoTallySync\Services\AgeingService::formatSlabLabel((string) $slab['key']) }}</th>
                                    @endforeach
                                    <th class="py-2 pr-3 text-right">@tallyLang('tally_sync::app.parties.on-account')</th>
                                    <th class="py-2 text-right">@tallyLang('tally_sync::app.parties.col-balance')</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                                @forelse ($displayedParties as $party)
                                    <tr>
                                        @if ($billType === 'receivable')
                                            <td class="py-2 pr-2">
                                                <input
                                                    type="checkbox"
                                                    name="ledger_guids[]"
                                                    value="{{ $party['ledger_guid'] }}"
                                                    class="h-5 w-5 rounded border-gray-300"
                                                />
                                            </td>
                                        @endif
                                        <td class="py-2 pr-3 font-semibold">{{ $party['party_name'] }}</td>
                                        <td class="py-2 pr-3 text-right font-mono">{{ \OpenTally\BagistoTallySync\Support\SignPresenter::presentFromPaise((int) ($party['buckets']['not_due'] ?? 0)) }}</td>
                                        @foreach ($ageing['slabs'] as $slab)
                                            <td class="py-2 pr-3 text-right font-mono">{{ \OpenTally\BagistoTallySync\Support\SignPresenter::presentFromPaise((int) ($party['buckets'][$slab['key']] ?? 0)) }}</td>
                                        @endforeach
                                        <td class="py-2 pr-3 text-right font-mono text-amber-700 dark:text-amber-400">{{ \OpenTally\BagistoTallySync\Support\SignPresenter::presentFromPaise((int) $party['on_account_paise']) }}</td>
                                        <td class="py-2 text-right font-mono font-bold">{{ \OpenTally\BagistoTallySync\Support\SignPresenter::presentFromPaise((int) $party['closing_balance_paise']) }}</td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="10" class="py-6 text-center text-gray-400">—</td>
                                    </tr>
                                @endforelse
                            </tbody>
                            @if ($allPartiesCount > 0)
                                <tfoot>
                                    <tr class="border-t-2 border-gray-300 bg-gray-50 font-bold dark:border-gray-700 dark:bg-gray-800">
                                        @if ($billType === 'receivable')
                                            <td class="py-2.5 pr-2"></td>
                                        @endif
                                        <td class="py-2.5 pr-3 text-gray-900 dark:text-white">
                                            Total ({{ number_format($allPartiesCount) }} Parties)
                                        </td>
                                        <td class="py-2.5 pr-3 text-right font-mono">{{ \OpenTally\BagistoTallySync\Support\SignPresenter::presentFromPaise((int) ($ageingTotalBuckets['not_due'] ?? 0)) }}</td>
                                        @foreach ($ageing['slabs'] as $slab)
                                            <td class="py-2.5 pr-3 text-right font-mono">{{ \OpenTally\BagistoTallySync\Support\SignPresenter::presentFromPaise((int) ($ageingTotalBuckets[$slab['key']] ?? 0)) }}</td>
                                        @endforeach
                                        <td class="py-2.5 pr-3 text-right font-mono text-amber-700 dark:text-amber-400">{{ \OpenTally\BagistoTallySync\Support\SignPresenter::presentFromPaise((int) ($ageingTotals['on_account_paise'] ?? 0)) }}</td>
                                        <td class="py-2.5 text-right font-mono text-blue-700 dark:text-blue-400">{{ \OpenTally\BagistoTallySync\Support\SignPresenter::presentFromPaise((int) ($ageingTotals['closing_balance_paise'] ?? 0)) }}</td>
                                    </tr>
                                </tfoot>
                            @endif
                        </table>
                    </div>
                </form>
            </div>
        @endif

        <div class="box-shadow rounded-xl bg-white p-4 dark:bg-gray-900">
            <x-admin::datagrid :src="route('admin.tally_sync.receivables.index', ['bill_type' => $billType])" />
        </div>
    @endif
</x-admin::layouts>
