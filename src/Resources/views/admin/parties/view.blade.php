<x-admin::layouts>
    <x-slot:title>
        {{ $ledger->name }} — 360° Party Profile
    </x-slot>

    @include('tally_sync::admin.partials.header', [
        'pageTitle' => $ledger->name,
        'pageSubtitle' => ($ledger->parent_group ?: 'Ledger').' · GSTIN: '.($ledger->gstin ?: 'URP').' · Closing: '.\OpenTally\BagistoTallySync\Support\SignPresenter::presentFromDecimal((string) $ledger->closing_balance),
    ])

    <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
        <a href="{{ route('admin.tally_sync.parties.index') }}" class="secondary-button min-h-[38px] text-xs!">
            &larr; @tallyLang('tally_sync::app.common.back')
        </a>

        <div class="flex flex-wrap items-center gap-2">
            <form method="POST" action="{{ route('admin.tally_sync.parties.favourite', $ledger->id) }}">
                @csrf
                <button type="submit" class="secondary-button min-h-[38px] text-xs!">
                    {{ $ledger->is_favourite ? '★ Favourited' : '☆ Mark Favourite' }}
                </button>
            </form>
            <a href="{{ route('admin.tally_sync.parties.statement', ['ledgerId' => $ledger->id, 'mode' => 'summary', 'locale' => $uiLocale]) }}" target="_blank" class="secondary-button min-h-[38px] text-xs!">
                @tallyLang('tally_sync::app.parties.summary-mode') PDF
            </a>
            <a href="{{ route('admin.tally_sync.parties.statement', ['ledgerId' => $ledger->id, 'mode' => 'detailed', 'locale' => $uiLocale]) }}" target="_blank" class="secondary-button min-h-[38px] text-xs!">
                @tallyLang('tally_sync::app.parties.detailed-mode') PDF
            </a>
            @if (bouncer()->hasPermission('tally_sync.reminders'))
                <form method="POST" action="{{ route('admin.tally_sync.reminders.send') }}">
                    @csrf
                    <input type="hidden" name="ledger_guid" value="{{ $ledger->tally_guid }}" />
                    <input type="hidden" name="channel" value="whatsapp_wa_me" />
                    <input type="hidden" name="locale" value="{{ $uiLocale }}" />
                    <button type="submit" class="primary-button min-h-[38px] text-xs!">
                        @tallyLang('tally_sync::app.ageing.send-reminder')
                    </button>
                </form>
            @endif
        </div>
    </div>

    @php
        $trendRows = $profile['monthly_trend'] ?? [];
        $trendLabels = array_values(array_unique(array_map(static fn (array $r): string => (string) $r['month'], $trendRows)));
        $salesByMonth = [];
        foreach ($trendRows as $r) {
            if (($r['voucher_type_parent'] ?? '') === 'sales') {
                $salesByMonth[$r['month']] = round(((int) $r['amount_paise']) / 100, 2);
            }
        }
        $trendDatasets = [[
            'label' => tally_t('tally_sync::app.dashboard.total-sales'),
            'data' => array_map(static fn (string $m): float => $salesByMonth[$m] ?? 0.0, $trendLabels),
            'backgroundColor' => '#2563EB',
        ]];
    @endphp

    <div class="mb-5 grid grid-cols-1 gap-4 lg:grid-cols-3">
        <div class="box-shadow rounded-xl bg-white p-4 dark:bg-gray-900 lg:col-span-2">
            <h2 class="mb-3 text-sm font-bold text-gray-900 dark:text-white">Monthly Sales Trend ({{ $period['fy_label'] }})</h2>
            <v-opentally-chart
                canvas-id="tally-party-trend-{{ $ledger->id }}"
                chart-type="bar"
                :labels='@json($trendLabels)'
                :datasets='@json($trendDatasets)'
                :height="240"
            ></v-opentally-chart>

            <h3 class="mb-2 mt-5 text-xs font-bold uppercase text-gray-500">Recent Vouchers</h3>
            <div class="max-w-full overflow-x-auto">
                <table class="w-full border-collapse text-left text-xs">
                    <thead>
                        <tr class="border-b border-gray-200 text-gray-500 dark:border-gray-800">
                            <th class="py-2 pr-3">Date</th>
                            <th class="py-2 pr-3">Voucher</th>
                            <th class="py-2 text-right">Amount</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                        @forelse ($profile['recent_vouchers'] ?? [] as $vch)
                            <tr>
                                <td class="py-2 pr-3 font-mono">{{ $vch->voucher_date }}</td>
                                <td class="py-2 pr-3">
                                    <a href="{{ route('admin.tally_sync.vouchers.view', $vch->id) }}" class="font-semibold text-blue-600 hover:underline">
                                        {{ $vch->voucher_type }} {{ $vch->voucher_number ?: '#'.$vch->id }}
                                    </a>
                                </td>
                                <td class="py-2 text-right font-mono font-bold">{{ \OpenTally\BagistoTallySync\Support\PaiseFormatter::formatInrDecimal((string) $vch->total_amount) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="3" class="py-5 text-center text-gray-400">—</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <div class="box-shadow rounded-xl bg-white p-4 dark:bg-gray-900">
            <h2 class="mb-3 text-sm font-bold text-gray-900 dark:text-white">
                @tallyLang('tally_sync::app.parties.followup-notes')
            </h2>

            <div class="mb-3 flex flex-wrap gap-1.5">
                @foreach ($quickReplies as $reply)
                    <form method="POST" action="{{ route('admin.tally_sync.parties.notes.store', $ledger->id) }}">
                        @csrf
                        <input type="hidden" name="note_type" value="quick_reply" />
                        <input type="hidden" name="body" value="{{ $reply }}" />
                        <button
                            type="submit"
                            class="cursor-pointer rounded-full border border-blue-200 bg-blue-50 px-2.5 py-1 text-[11px] font-semibold text-blue-800 hover:bg-blue-100 dark:border-blue-900 dark:bg-blue-950/50 dark:text-blue-200"
                        >
                            + {{ $reply }}
                        </button>
                    </form>
                @endforeach
            </div>

            <form
                method="POST"
                action="{{ route('admin.tally_sync.parties.notes.store', $ledger->id) }}"
                class="mb-4 space-y-2 text-xs"
            >
                @csrf
                <textarea
                    name="body"
                    rows="2"
                    required
                    placeholder="Add call log or payment follow-up note..."
                    class="w-full rounded-lg border border-gray-300 bg-white p-2.5 dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100"
                ></textarea>
                <div class="flex items-center gap-2">
                    <input
                        type="date"
                        name="next_followup_date"
                        class="min-h-[36px] flex-1 rounded-lg border border-gray-300 bg-white px-2.5 dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100"
                    />
                    <button type="submit" class="primary-button min-h-[36px] text-xs!">
                        @tallyLang('tally_sync::app.parties.add-note')
                    </button>
                </div>
            </form>

            <div class="space-y-2.5 text-xs">
                @forelse ($profile['notes'] ?? [] as $note)
                    <div class="rounded-lg border border-gray-200 p-2.5 dark:border-gray-800">
                        <div class="flex items-center justify-between text-[10px] font-bold uppercase text-gray-500">
                            <span>{{ str_replace('_', ' ', (string) ($note['note_type'] ?? 'manual')) }}</span>
                            <span>{{ $note['next_followup_date'] ?? '' }}</span>
                        </div>
                        <p class="mt-1 text-gray-800 dark:text-gray-200">{{ $note['body'] }}</p>
                    </div>
                @empty
                    <p class="text-gray-400">—</p>
                @endforelse
            </div>
        </div>
    </div>

    @include('tally_sync::admin.partials.chart-component')
</x-admin::layouts>
