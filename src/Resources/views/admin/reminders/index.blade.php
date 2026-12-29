<x-admin::layouts>
    <x-slot:title>
        @tallyLang('tally_sync::app.ageing.rules-title')
    </x-slot>

    @include('tally_sync::admin.partials.header', [
        'pageTitle' => tally_t('tally_sync::app.ageing.rules-title'),
        'pageSubtitle' => tally_t('tally_sync::app.ageing.auto-stop-badge'),
    ])

    @include('tally_sync::admin.partials.whatsapp-banner')

    @if (! $activeCompany)
        @include('tally_sync::admin.partials.empty-company')
    @else
        @php
            $editingRule = is_numeric(request('edit_rule'))
                ? $rules->firstWhere('id', (int) request('edit_rule'))
                : null;
        @endphp

        <div class="box-shadow mb-5 rounded-xl bg-white p-4 dark:bg-gray-900">
            <h2 class="mb-3 text-sm font-bold text-gray-900 dark:text-white">
                @tallyLang('tally_sync::app.ageing.instant-reminder')
            </h2>
            <form
                method="POST"
                action="{{ route('admin.tally_sync.reminders.send') }}"
                class="grid grid-cols-1 gap-3 text-xs sm:grid-cols-2 lg:grid-cols-4"
            >
                @csrf
                <input type="hidden" name="company_id" value="{{ $activeCompany->id }}" />

                <div class="min-w-0 lg:col-span-2">
                    <label class="mb-1 block text-[11px] font-bold uppercase text-gray-500">@tallyLang('tally_sync::app.common.party')</label>
                    <select
                        name="ledger_guid"
                        required
                        class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                    >
                        <option value="">Select Overdue Debtor</option>
                        @foreach ($debtors as $debtor)
                            <option value="{{ $debtor->tally_guid }}">
                                {{ $debtor->name }} ({{ \OpenTally\BagistoTallySync\Support\SignPresenter::presentFromDecimal((string) $debtor->closing_balance) }}){{ $debtor->mobile ? ' · '.$debtor->mobile : '' }}
                            </option>
                        @endforeach
                    </select>
                </div>

                <div class="min-w-0">
                    <label class="mb-1 block text-[11px] font-bold uppercase text-gray-500">Channel</label>
                    <select
                        name="channel"
                        class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                    >
                        <option value="whatsapp_wa_me">WhatsApp (wa.me)</option>
                        <option value="whatsapp_cloud">WhatsApp Cloud API</option>
                        <option value="email">Email</option>
                        <option value="sms">SMS</option>
                    </select>
                </div>

                <div class="flex items-end gap-2">
                    <div class="min-w-0 flex-1">
                        <label class="mb-1 block text-[11px] font-bold uppercase text-gray-500">Locale</label>
                        <select
                            name="locale"
                            class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-2.5 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                        >
                            <option value="hi_Latn" @selected($uiLocale === 'hi_Latn')>Hinglish</option>
                            <option value="en" @selected($uiLocale === 'en')>EN</option>
                            <option value="hi_IN" @selected($uiLocale === 'hi_IN')>हिन्दी</option>
                        </select>
                    </div>
                    <button
                        type="submit"
                        class="inline-flex min-h-[44px] cursor-pointer items-center justify-center rounded-lg bg-emerald-600 px-4 text-xs font-bold text-white hover:bg-emerald-700 md:min-h-[38px]"
                    >
                        @tallyLang('tally_sync::app.ageing.send-reminder')
                    </button>
                </div>
            </form>
        </div>

        <div class="mb-5 grid grid-cols-1 gap-4 lg:grid-cols-2">
            <form
                method="POST"
                action="{{ $editingRule ? route('admin.tally_sync.reminders.rules.update', $editingRule->id) : route('admin.tally_sync.reminders.rules.store') }}"
                class="box-shadow min-w-0 rounded-xl bg-white p-4 dark:bg-gray-900"
            >
                @csrf
                @if ($editingRule)
                    @method('PUT')
                @endif
                <input type="hidden" name="company_id" value="{{ $activeCompany->id }}" />

                <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                    <h2 class="text-sm font-bold text-gray-900 dark:text-white">
                        {{ $editingRule ? tally_t('tally_sync::app.ageing.edit-rule').': '.$editingRule->name : 'Create Cloud Auto-Reminder Rule' }}
                    </h2>
                    @if ($editingRule)
                        <a
                            href="{{ route('admin.tally_sync.reminders.index') }}"
                            class="secondary-button inline-flex min-h-[44px] items-center text-xs! md:min-h-[32px]"
                        >
                            @tallyLang('tally_sync::app.common.cancel')
                        </a>
                    @endif
                </div>

                <div class="grid grid-cols-1 gap-3 text-xs sm:grid-cols-2">
                    <input
                        type="text"
                        name="name"
                        value="{{ $editingRule?->name ?? '' }}"
                        required
                        placeholder="Rule Name (e.g. 7d Overdue WhatsApp)"
                        class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base sm:col-span-2 dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                    />
                    <select
                        name="scope_type"
                        class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-2.5 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                    >
                        <option value="all_debtors" @selected(($editingRule?->scope_type ?? 'all_debtors') === 'all_debtors')>All Sundry Debtors</option>
                        <option value="ledger_group" @selected($editingRule?->scope_type === 'ledger_group')>Specific Ledger Group</option>
                        <option value="party" @selected($editingRule?->scope_type === 'party')>Specific Party</option>
                    </select>
                    <input
                        type="text"
                        name="scope_value"
                        value="{{ $editingRule?->scope_value ?? '' }}"
                        list="tally-debtors-scope-list"
                        placeholder="Group Name or Party GUID (optional)"
                        class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                    />
                    <datalist id="tally-debtors-scope-list">
                        @foreach ($debtors as $debtor)
                            <option value="{{ $debtor->tally_guid }}">{{ $debtor->name }}</option>
                        @endforeach
                    </datalist>

                    <select
                        name="channel"
                        class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-2.5 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                    >
                        <option value="whatsapp_cloud" @selected(($editingRule?->channel ?? 'whatsapp_cloud') === 'whatsapp_cloud')>WhatsApp Cloud</option>
                        <option value="email" @selected($editingRule?->channel === 'email')>Email</option>
                        <option value="sms" @selected($editingRule?->channel === 'sms')>SMS</option>
                    </select>
                    <select
                        name="cadence"
                        class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-2.5 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                    >
                        <option value="daily" @selected($editingRule?->cadence === 'daily')>@tallyLang('tally_sync::app.ageing.cadence-daily')</option>
                        <option value="on_due" @selected(($editingRule?->cadence ?? 'on_due') === 'on_due')>On Due Date</option>
                        <option value="before_due" @selected($editingRule?->cadence === 'before_due')>Before Due Date</option>
                        <option value="after_due" @selected($editingRule?->cadence === 'after_due')>After Due Date</option>
                        <option value="weekly" @selected($editingRule?->cadence === 'weekly')>Weekly</option>
                        <option value="monthly" @selected($editingRule?->cadence === 'monthly')>Monthly</option>
                    </select>
                    <input
                        type="number"
                        name="offset_days"
                        value="{{ $editingRule?->offset_days ?? 3 }}"
                        placeholder="Offset Days"
                        class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                    />
                    <input
                        type="text"
                        name="send_time_ist"
                        value="{{ $editingRule?->send_time_ist ?? '10:00' }}"
                        placeholder="HH:MM IST"
                        class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 font-mono text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                    />
                    <input
                        type="number"
                        step="0.01"
                        min="0"
                        name="min_overdue_amount"
                        value="{{ $editingRule?->min_overdue_amount ?? 500 }}"
                        placeholder="Min Overdue Rs."
                        class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                    />
                    <select
                        name="template_locale"
                        class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-2.5 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                    >
                        <option value="hi_Latn" @selected(($editingRule?->template_locale ?? 'hi_Latn') === 'hi_Latn')>Hinglish</option>
                        <option value="en" @selected($editingRule?->template_locale === 'en')>EN</option>
                        <option value="hi_IN" @selected($editingRule?->template_locale === 'hi_IN')>हिन्दी</option>
                    </select>
                    <label class="inline-flex min-h-[44px] cursor-pointer items-center gap-2 font-semibold md:min-h-[34px]">
                        <input type="hidden" name="auto_stop_on_paid" value="0" />
                        <input type="checkbox" name="auto_stop_on_paid" value="1" class="h-5 w-5 rounded border-gray-300" @checked($editingRule ? (bool) $editingRule->auto_stop_on_paid : true) />
                        <span>@tallyLang('tally_sync::app.ageing.auto-stop-badge')</span>
                    </label>
                    <label class="inline-flex min-h-[44px] cursor-pointer items-center gap-2 font-semibold md:min-h-[34px]">
                        <input type="hidden" name="is_enabled" value="0" />
                        <input type="checkbox" name="is_enabled" value="1" class="h-5 w-5 rounded border-gray-300" @checked($editingRule ? (bool) $editingRule->is_enabled : true) />
                        <span>Rule Enabled</span>
                    </label>
                </div>

                <div class="mt-4 flex justify-end">
                    <button type="submit" class="primary-button min-h-[44px] w-full text-xs! sm:w-auto md:min-h-[38px]">
                        @tallyLang('tally_sync::app.common.save')
                    </button>
                </div>
            </form>

            <div class="box-shadow min-w-0 rounded-xl bg-white p-4 dark:bg-gray-900">
                <h2 class="mb-3 text-sm font-bold text-gray-900 dark:text-white">Active Rules ({{ $rules->count() }})</h2>
                <div class="space-y-2.5 text-xs">
                    @forelse ($rules as $rule)
                        <div class="flex flex-col gap-2.5 rounded-lg border border-gray-200 p-3 dark:border-gray-800 sm:flex-row sm:items-center sm:justify-between">
                            <div class="w-full min-w-0 sm:w-auto sm:flex-1">
                                <div class="font-bold">{{ $rule->name }}</div>
                                <div class="text-[11px] text-gray-500">
                                    {{ $rule->channel }} &middot; {{ $rule->cadence }} ({{ $rule->offset_days }}d) &middot; {{ $rule->send_time_ist }} IST &middot; {{ $rule->template_locale }}
                                </div>
                            </div>
                            <div class="flex flex-wrap items-center gap-1.5">
                                <form method="POST" action="{{ route('admin.tally_sync.reminders.rules.toggle', $rule->id) }}">
                                    @csrf
                                    <button
                                        type="submit"
                                        class="inline-flex min-h-[44px] cursor-pointer items-center rounded-lg border px-3 text-xs font-bold md:min-h-[34px] {{ $rule->is_enabled ? 'border-emerald-300 bg-emerald-50 text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-200' : 'border-amber-300 bg-amber-50 text-amber-800 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-200' }}"
                                    >
                                        {{ $rule->is_enabled ? 'ON' : 'OFF' }}
                                    </button>
                                </form>
                                <a
                                    href="{{ route('admin.tally_sync.reminders.index', ['edit_rule' => $rule->id]) }}"
                                    class="secondary-button inline-flex min-h-[44px] items-center text-xs! md:min-h-[34px]"
                                >
                                    @tallyLang('tally_sync::app.common.edit')
                                </a>
                                <form method="POST" action="{{ route('admin.tally_sync.reminders.rules.destroy', $rule->id) }}">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="inline-flex min-h-[44px] cursor-pointer items-center rounded-lg bg-rose-50 px-3 text-xs font-bold text-rose-700 hover:bg-rose-100 md:min-h-[34px]">
                                        @tallyLang('tally_sync::app.common.delete')
                                    </button>
                                </form>
                            </div>
                        </div>
                    @empty
                        <p class="text-gray-400">—</p>
                    @endforelse
                </div>
            </div>
        </div>

        <div class="box-shadow rounded-xl bg-white p-4 dark:bg-gray-900">
            <h2 class="mb-3 text-sm font-bold text-gray-900 dark:text-white">
                @tallyLang('tally_sync::app.ageing.logs-title')
            </h2>
            <div class="max-w-full overflow-x-auto">
                <table class="w-full border-collapse text-left text-xs">
                    <thead>
                        <tr class="border-b border-gray-200 text-gray-500 dark:border-gray-800">
                            <th class="py-2 pr-3">Type</th>
                            <th class="py-2 pr-3">Channel</th>
                            <th class="py-2 pr-3">Recipient</th>
                            <th class="py-2 pr-3">Locale</th>
                            <th class="py-2 pr-3">Status</th>
                            <th class="py-2 text-right">Sent At</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                        @forelse ($logs as $log)
                            <tr>
                                <td class="py-2 pr-3 font-medium">{{ $log->message_type }}</td>
                                <td class="py-2 pr-3">{{ $log->channel }}</td>
                                <td class="py-2 pr-3 font-mono">{{ $log->recipient_masked ?: '—' }}</td>
                                <td class="py-2 pr-3">{{ $log->locale }}</td>
                                <td class="py-2 pr-3">{{ strtoupper((string) $log->status) }}</td>
                                <td class="py-2 text-right text-gray-500">{{ $log->sent_at?->format('d M Y H:i') ?? '—' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="py-6 text-center text-gray-400">—</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</x-admin::layouts>
