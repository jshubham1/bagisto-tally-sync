<x-admin::layouts>
    <x-slot:title>
        @tallyLang('tally_sync::app.parties.receivables-tab')
    </x-slot>

    @include('tally_sync::admin.partials.header', [
        'pageTitle' => $billType === 'payable' ? tally_t('tally_sync::app.parties.payables-tab') : tally_t('tally_sync::app.parties.receivables-tab'),
        'pageSubtitle' => 'Customizable overdue ageing slabs with exact On Account residual.',
    ])

    @if (! $activeCompany)
        @include('tally_sync::admin.partials.empty-company')
    @else
        <form
            method="GET"
            action="{{ route('admin.tally_sync.receivables.index') }}"
            class="box-shadow mb-5 flex flex-wrap items-end gap-3 rounded-xl bg-white p-4 dark:bg-gray-900"
        >
            <div>
                <label class="mb-1 block text-[11px] font-bold text-gray-500">Type</label>
                <select name="bill_type" class="min-h-[38px] rounded-lg border border-gray-300 bg-white px-3 text-xs font-semibold dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100">
                    <option value="receivable" @selected($billType === 'receivable')>Receivables (Debtors)</option>
                    <option value="payable" @selected($billType === 'payable')>Payables (Creditors)</option>
                </select>
            </div>
            <div>
                <label class="mb-1 block text-[11px] font-bold text-gray-500">As Of Date</label>
                <input type="date" name="as_of_date" value="{{ $asOfDate }}" class="min-h-[38px] rounded-lg border border-gray-300 bg-white px-3 text-xs dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100" />
            </div>
            <div>
                <label class="mb-1 block text-[11px] font-bold text-gray-500">Custom Slabs (Days)</label>
                <input type="text" name="slabs" value="{{ $slabsInput }}" placeholder="30,60,90,120" class="min-h-[38px] rounded-lg border border-gray-300 bg-white px-3 font-mono text-xs dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100" />
            </div>
            <button type="submit" class="primary-button min-h-[38px] text-xs!">@tallyLang('tally_sync::app.common.apply')</button>
        </form>

        @if ($ageing)
            <div class="box-shadow mb-5 rounded-xl bg-white p-4 dark:bg-gray-900">
                <form method="POST" action="{{ route('admin.tally_sync.reminders.send') }}">
                    @csrf
                    <input type="hidden" name="channel" value="whatsapp_wa_me" />
                    <input type="hidden" name="locale" value="{{ $uiLocale }}" />

                    <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                        <h2 class="text-sm font-bold text-gray-900 dark:text-white">
                            Ageing Matrix ({{ count($ageing['parties']) }} Parties)
                        </h2>
                        @if ($billType === 'receivable' && bouncer()->hasPermission('tally_sync.reminders'))
                            <button type="submit" class="primary-button min-h-[36px] text-xs!">
                                @tallyLang('tally_sync::app.ageing.send-reminder') (Selected)
                            </button>
                        @endif
                    </div>

                    <div class="max-w-full overflow-x-auto">
                        <table class="w-full min-w-[900px] border-collapse text-left text-xs">
                            <thead>
                                <tr class="border-b border-gray-200 text-gray-500 dark:border-gray-800">
                                    @if ($billType === 'receivable')
                                        <th class="py-2 pr-2 w-8"></th>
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
                                @forelse ($ageing['parties'] as $party)
                                    <tr>
                                        @if ($billType === 'receivable')
                                            <td class="py-2 pr-2">
                                                <input type="checkbox" name="ledger_guids[]" value="{{ $party['ledger_guid'] }}" />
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
