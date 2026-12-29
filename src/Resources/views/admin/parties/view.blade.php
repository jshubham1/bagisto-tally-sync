<x-admin::layouts>
    <x-slot:title>
        {{ $ledger->name }} — 360° Party Profile
    </x-slot>

    @include('tally_sync::admin.partials.header', [
        'pageTitle' => $ledger->name,
        'pageSubtitle' => ($ledger->parent_group ?: 'Ledger').' · GSTIN: '.($ledger->gstin ?: 'URP').' · Closing: '.\OpenTally\BagistoTallySync\Support\SignPresenter::presentFromDecimal((string) $ledger->closing_balance),
    ])

    @include('tally_sync::admin.partials.whatsapp-banner')

    <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
        <a
            href="{{ route('admin.tally_sync.parties.index') }}"
            class="secondary-button inline-flex min-h-[44px] items-center text-xs! md:min-h-[38px]"
        >
            &larr; @tallyLang('tally_sync::app.common.back')
        </a>

        <div class="flex flex-wrap items-center gap-2">
            <form method="POST" action="{{ route('admin.tally_sync.parties.favourite', $ledger->id) }}">
                @csrf
                <button type="submit" class="secondary-button min-h-[44px] text-xs! md:min-h-[38px]">
                    {{ $ledger->is_favourite ? '★ Favourited' : '☆ Mark Favourite' }}
                </button>
            </form>
            <a
                href="{{ route('admin.tally_sync.parties.statement', ['ledgerId' => $ledger->id, 'mode' => 'summary', 'from' => $period['from'], 'to' => $period['to'], 'locale' => $uiLocale]) }}"
                target="_blank"
                class="secondary-button inline-flex min-h-[44px] items-center text-xs! md:min-h-[38px]"
            >
                @tallyLang('tally_sync::app.parties.summary-mode') PDF
            </a>
            <a
                href="{{ route('admin.tally_sync.parties.statement', ['ledgerId' => $ledger->id, 'mode' => 'detailed', 'from' => $period['from'], 'to' => $period['to'], 'locale' => $uiLocale]) }}"
                target="_blank"
                class="secondary-button inline-flex min-h-[44px] items-center text-xs! md:min-h-[38px]"
            >
                @tallyLang('tally_sync::app.parties.detailed-mode') PDF
            </a>
            <a
                href="{{ route('admin.tally_sync.parties.statement', ['ledgerId' => $ledger->id, 'format' => 'html', 'mode' => 'detailed', 'from' => $period['from'], 'to' => $period['to'], 'locale' => $uiLocale]) }}"
                target="_blank"
                class="secondary-button inline-flex min-h-[44px] items-center text-xs! md:min-h-[38px]"
            >
                @tallyLang('tally_sync::app.parties.open-html-statement')
            </a>
            @if (bouncer()->hasPermission('tally_sync.reminders'))
                <form method="POST" action="{{ route('admin.tally_sync.reminders.send') }}">
                    @csrf
                    <input type="hidden" name="ledger_guid" value="{{ $ledger->tally_guid }}" />
                    <input type="hidden" name="channel" value="whatsapp_wa_me" />
                    <input type="hidden" name="locale" value="{{ $uiLocale }}" />
                    <button type="submit" class="inline-flex min-h-[44px] cursor-pointer items-center rounded-lg bg-emerald-600 px-3.5 text-xs font-bold text-white hover:bg-emerald-700 md:min-h-[38px]">
                        @tallyLang('tally_sync::app.ageing.send-reminder')
                    </button>
                </form>
            @endif
        </div>
    </div>

    <form
        method="GET"
        action="{{ route('admin.tally_sync.parties.view', $ledger->id) }}"
        class="box-shadow mb-4 grid grid-cols-1 gap-3 rounded-xl bg-white p-4 dark:bg-gray-900 sm:grid-cols-3"
    >
        <input type="hidden" name="period_mode" value="custom" />
        <div class="min-w-0">
            <label class="mb-1 block text-[11px] font-bold uppercase text-gray-500">@tallyLang('tally_sync::app.common.from-date')</label>
            <input
                type="date"
                name="from"
                value="{{ $period['from'] }}"
                class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
            />
        </div>
        <div class="min-w-0">
            <label class="mb-1 block text-[11px] font-bold uppercase text-gray-500">@tallyLang('tally_sync::app.common.to-date')</label>
            <input
                type="date"
                name="to"
                value="{{ $period['to'] }}"
                class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
            />
        </div>
        <div class="flex items-end">
            <button type="submit" class="primary-button min-h-[44px] w-full text-xs! md:min-h-[38px]">
                @tallyLang('tally_sync::app.common.apply')
            </button>
        </div>
    </form>

    @php
        $ageingData = $profile['ageing'] ?? null;
        $partyAgeing = is_array($ageingData['parties'] ?? null) ? ($ageingData['parties'][0] ?? null) : null;
        $ageingSlabs = is_array($ageingData['slabs'] ?? null) ? $ageingData['slabs'] : [];
    @endphp

    @if ($partyAgeing)
        <div class="box-shadow mb-5 rounded-xl bg-white p-4 dark:bg-gray-900">
            <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-sm font-bold text-gray-900 dark:text-white">
                    @tallyLang('tally_sync::app.parties.ageing-breakdown') (As of {{ $ageingData['as_of_date'] ?? $period['to'] }})
                </h2>
                <span class="font-mono text-xs font-bold text-blue-700 dark:text-blue-400">
                    @tallyLang('tally_sync::app.parties.col-balance'):
                    {{ \OpenTally\BagistoTallySync\Support\SignPresenter::presentFromPaise((int) ($partyAgeing['closing_balance_paise'] ?? 0)) }}
                </span>
            </div>

            <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-7">
                <div class="min-w-0 rounded-lg bg-emerald-50 p-3 dark:bg-emerald-950/40">
                    <div class="truncate text-[11px] font-bold uppercase text-emerald-700 dark:text-emerald-300">
                        {{ \OpenTally\BagistoTallySync\Services\AgeingService::formatSlabLabel('not_due') }}
                    </div>
                    <div class="mt-1 truncate font-mono text-sm font-extrabold text-emerald-900 dark:text-emerald-200">
                        {{ \OpenTally\BagistoTallySync\Support\SignPresenter::presentFromPaise((int) ($partyAgeing['buckets']['not_due'] ?? 0)) }}
                    </div>
                </div>

                @foreach ($ageingSlabs as $slab)
                    <div class="min-w-0 rounded-lg bg-gray-50 p-3 dark:bg-gray-800">
                        <div class="truncate text-[11px] font-bold uppercase text-gray-500 dark:text-gray-400">
                            {{ \OpenTally\BagistoTallySync\Services\AgeingService::formatSlabLabel((string) $slab['key']) }}
                        </div>
                        <div class="mt-1 truncate font-mono text-sm font-extrabold text-gray-900 dark:text-white">
                            {{ \OpenTally\BagistoTallySync\Support\SignPresenter::presentFromPaise((int) ($partyAgeing['buckets'][$slab['key']] ?? 0)) }}
                        </div>
                    </div>
                @endforeach

                <div class="min-w-0 rounded-lg bg-amber-50 p-3 dark:bg-amber-950/40">
                    <div class="truncate text-[11px] font-bold uppercase text-amber-700 dark:text-amber-300">
                        @tallyLang('tally_sync::app.parties.on-account')
                    </div>
                    <div class="mt-1 truncate font-mono text-sm font-extrabold text-amber-900 dark:text-amber-200">
                        {{ \OpenTally\BagistoTallySync\Support\SignPresenter::presentFromPaise((int) ($partyAgeing['on_account_paise'] ?? 0)) }}
                    </div>
                </div>
            </div>

            @if (! empty($partyAgeing['bills']))
                <div class="mt-4 max-w-full overflow-x-auto">
                    <table class="w-full border-collapse text-left text-xs">
                        <thead>
                            <tr class="border-b border-gray-200 text-gray-500 dark:border-gray-800">
                                <th class="py-2 pr-3">@tallyLang('tally_sync::app.parties.col-bill-no')</th>
                                <th class="py-2 pr-3">@tallyLang('tally_sync::app.common.date')</th>
                                <th class="py-2 pr-3">@tallyLang('tally_sync::app.parties.col-due-date')</th>
                                <th class="py-2 pr-3 text-right">@tallyLang('tally_sync::app.parties.col-overdue')</th>
                                <th class="py-2 text-right">@tallyLang('tally_sync::app.parties.col-pending')</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                            @foreach ($partyAgeing['bills'] as $bill)
                                <tr>
                                    <td class="py-2 pr-3 font-mono font-semibold">{{ $bill['bill_name'] }}</td>
                                    <td class="py-2 pr-3 font-mono">{{ $bill['bill_date'] ?? '—' }}</td>
                                    <td class="py-2 pr-3 font-mono">{{ $bill['due_date'] ?? '—' }}</td>
                                    <td class="py-2 pr-3 text-right font-mono {{ ((int) ($bill['overdue_days'] ?? 0)) > 0 ? 'font-bold text-rose-600' : 'text-emerald-600' }}">
                                        {{ ((int) ($bill['overdue_days'] ?? 0)) > 0 ? $bill['overdue_days'].'d' : tally_t('tally_sync::app.parties.ageing-not-due') }}
                                    </td>
                                    <td class="py-2 text-right font-mono font-bold">
                                        {{ \OpenTally\BagistoTallySync\Support\SignPresenter::presentFromPaise((int) ($bill['pending_amount_paise'] ?? 0)) }}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    @endif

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
        <div class="box-shadow min-w-0 rounded-xl bg-white p-4 dark:bg-gray-900 lg:col-span-2">
            <h2 class="mb-3 text-sm font-bold text-gray-900 dark:text-white">Monthly Sales Trend ({{ $period['fy_label'] }})</h2>
            <v-opentally-chart
                canvas-id="tally-party-trend-{{ $ledger->id }}"
                chart-type="bar"
                :labels='@json($trendLabels)'
                :datasets='@json($trendDatasets)'
                :height="240"
            ></v-opentally-chart>

            <h3 class="mb-2 mt-5 text-xs font-bold uppercase text-gray-500">
                @tallyLang('tally_sync::app.parties.running-statement')
            </h3>
            <div class="max-w-full overflow-x-auto">
                <table class="w-full min-w-[640px] border-collapse text-left text-xs">
                    <thead>
                        <tr class="border-b border-gray-200 text-gray-500 dark:border-gray-800">
                            <th class="py-2 pr-3">Date</th>
                            <th class="py-2 pr-3">Voucher</th>
                            <th class="py-2 pr-3">Particulars</th>
                            <th class="py-2 pr-3 text-right">Debit</th>
                            <th class="py-2 pr-3 text-right">Credit</th>
                            <th class="py-2 text-right">@tallyLang('tally_sync::app.parties.running-balance')</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                        <tr class="bg-gray-50 font-semibold dark:bg-gray-800/60">
                            <td class="py-2 pr-3 font-mono">{{ $statement['period_from'] ?? $period['from'] }}</td>
                            <td class="py-2 pr-3">Opening</td>
                            <td class="py-2 pr-3">Opening Balance</td>
                            <td class="py-2 pr-3 text-right font-mono"></td>
                            <td class="py-2 pr-3 text-right font-mono"></td>
                            <td class="py-2 text-right font-mono font-bold">{{ $statement['opening_balance_display'] ?? \OpenTally\BagistoTallySync\Support\SignPresenter::presentFromDecimal((string) $ledger->opening_balance) }}</td>
                        </tr>
                        @forelse (($statement['entries'] ?? []) as $entry)
                            <tr>
                                <td class="py-2 pr-3 font-mono">{{ $entry['voucher_date'] ?? '' }}</td>
                                <td class="py-2 pr-3">
                                    @if (! empty($entry['voucher_id']))
                                        <a href="{{ route('admin.tally_sync.vouchers.view', $entry['voucher_id']) }}" class="font-semibold text-blue-600 hover:underline">
                                            {{ $entry['voucher_type'] ?? '' }} {{ $entry['voucher_number'] ?? '#'.$entry['voucher_id'] }}
                                        </a>
                                    @else
                                        {{ $entry['voucher_type'] ?? '' }} {{ $entry['voucher_number'] ?? '' }}
                                    @endif
                                </td>
                                <td class="py-2 pr-3 text-gray-600 dark:text-gray-300">{{ $entry['particulars'] ?? ($entry['narration'] ?? '—') }}</td>
                                <td class="py-2 pr-3 text-right font-mono">{{ $entry['debit'] ?? '' }}</td>
                                <td class="py-2 pr-3 text-right font-mono">{{ $entry['credit'] ?? '' }}</td>
                                <td class="py-2 text-right font-mono font-bold">{{ $entry['running_balance'] ?? '' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="py-5 text-center text-gray-400">—</td></tr>
                        @endforelse
                    </tbody>
                    <tfoot>
                        <tr class="border-t-2 border-gray-300 bg-gray-50 font-bold dark:border-gray-700 dark:bg-gray-800">
                            <td colspan="3" class="py-2.5 pr-3">Period Totals &amp; Closing Balance</td>
                            <td class="py-2.5 pr-3 text-right font-mono">{{ $statement['total_debit_display'] ?? '' }}</td>
                            <td class="py-2.5 pr-3 text-right font-mono">{{ $statement['total_credit_display'] ?? '' }}</td>
                            <td class="py-2.5 text-right font-mono text-blue-700 dark:text-blue-400">{{ $statement['closing_balance_display'] ?? \OpenTally\BagistoTallySync\Support\SignPresenter::presentFromDecimal((string) $ledger->closing_balance) }}</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>

        <div class="box-shadow min-w-0 rounded-xl bg-white p-4 dark:bg-gray-900">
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
                            class="inline-flex min-h-[44px] cursor-pointer items-center rounded-full border border-blue-200 bg-blue-50 px-3 text-xs font-semibold text-blue-800 hover:bg-blue-100 dark:border-blue-900 dark:bg-blue-950/50 dark:text-blue-200 md:min-h-[32px] md:text-[11px]"
                        >
                            + {{ $reply }}
                        </button>
                    </form>
                @endforeach
            </div>

            <form
                method="POST"
                action="{{ route('admin.tally_sync.parties.notes.store', $ledger->id) }}"
                class="mb-4 space-y-2.5 text-xs"
            >
                @csrf
                <textarea
                    name="body"
                    rows="2"
                    required
                    placeholder="Add call log or payment follow-up note..."
                    class="w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white p-2.5 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:text-xs"
                ></textarea>
                <div class="flex flex-wrap items-center gap-2">
                    <input
                        type="date"
                        name="next_followup_date"
                        class="min-h-[44px] w-full min-w-0 flex-1 rounded-lg border border-gray-300 bg-white px-2.5 text-base sm:w-auto dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                    />
                    <button type="submit" class="primary-button min-h-[44px] w-full text-xs! sm:w-auto md:min-h-[38px]">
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

            @if (! empty($communicationLogs) && $communicationLogs->isNotEmpty())
                <h3 class="mb-2 mt-5 text-xs font-bold uppercase text-gray-500">
                    @tallyLang('tally_sync::app.ageing.logs-title')
                </h3>
                <div class="space-y-2 text-xs">
                    @foreach ($communicationLogs->take(10) as $comm)
                        <div class="flex items-center justify-between gap-2 rounded-lg bg-gray-50 px-3 py-2 dark:bg-gray-800">
                            <div class="min-w-0">
                                <div class="truncate font-semibold">{{ $comm->message_type }} &middot; {{ $comm->channel }}</div>
                                <div class="text-[10px] text-gray-500">{{ $comm->sent_at?->format('d M Y H:i') ?? '—' }}</div>
                            </div>
                            <span class="shrink-0 font-mono text-[10px] font-bold uppercase">{{ $comm->status }}</span>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    </div>

    @include('tally_sync::admin.partials.chart-component')
</x-admin::layouts>
