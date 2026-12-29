<x-admin::layouts>
    <x-slot:title>
        @tallyLang('tally_sync::app.ageing.rules-title')
    </x-slot>

    @include('tally_sync::admin.partials.header', [
        'pageTitle' => tally_t('tally_sync::app.ageing.rules-title'),
        'pageSubtitle' => tally_t('tally_sync::app.ageing.auto-stop-badge'),
    ])

    @if (! $activeCompany)
        @include('tally_sync::admin.partials.empty-company')
    @else
        <div class="mb-5 grid grid-cols-1 gap-4 lg:grid-cols-2">
            <form
                method="POST"
                action="{{ route('admin.tally_sync.reminders.rules.store') }}"
                class="box-shadow rounded-xl bg-white p-4 dark:bg-gray-900"
            >
                @csrf
                <input type="hidden" name="company_id" value="{{ $activeCompany->id }}" />

                <h2 class="mb-3 text-sm font-bold text-gray-900 dark:text-white">
                    Create Cloud Auto-Reminder Rule
                </h2>

                <div class="grid grid-cols-1 gap-2.5 text-xs sm:grid-cols-2">
                    <input type="text" name="name" required placeholder="Rule Name (e.g. 7d Overdue WhatsApp)" class="min-h-[38px] rounded-lg border border-gray-300 bg-white px-3 sm:col-span-2 dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100" />
                    <select name="scope_type" class="min-h-[38px] rounded-lg border border-gray-300 bg-white px-2.5 dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100">
                        <option value="all_debtors">All Sundry Debtors</option>
                        <option value="ledger_group">Specific Ledger Group</option>
                        <option value="party">Specific Party GUID</option>
                    </select>
                    <input type="text" name="scope_value" placeholder="Group Name or GUID (optional)" class="min-h-[38px] rounded-lg border border-gray-300 bg-white px-3 dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100" />
                    <select name="channel" class="min-h-[38px] rounded-lg border border-gray-300 bg-white px-2.5 dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100">
                        <option value="whatsapp_cloud">WhatsApp Cloud</option>
                        <option value="email">Email</option>
                        <option value="sms">SMS</option>
                    </select>
                    <select name="cadence" class="min-h-[38px] rounded-lg border border-gray-300 bg-white px-2.5 dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100">
                        <option value="on_due">On Due Date</option>
                        <option value="before_due">Before Due Date</option>
                        <option value="after_due">After Due Date</option>
                        <option value="weekly">Weekly</option>
                        <option value="monthly">Monthly</option>
                    </select>
                    <input type="number" name="offset_days" value="3" placeholder="Offset Days" class="min-h-[38px] rounded-lg border border-gray-300 bg-white px-3 dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100" />
                    <input type="text" name="send_time_ist" value="10:00" placeholder="HH:MM IST" class="min-h-[38px] rounded-lg border border-gray-300 bg-white px-3 font-mono dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100" />
                    <input type="number" step="0.01" min="0" name="min_overdue_amount" value="500" placeholder="Min Overdue Rs." class="min-h-[38px] rounded-lg border border-gray-300 bg-white px-3 dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100" />
                    <select name="template_locale" class="min-h-[38px] rounded-lg border border-gray-300 bg-white px-2.5 dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100">
                        <option value="hi_Latn">Hinglish</option>
                        <option value="en">EN</option>
                        <option value="hi_IN">हिन्दी</option>
                    </select>
                    <label class="inline-flex items-center gap-2 font-semibold">
                        <input type="hidden" name="auto_stop_on_paid" value="0" />
                        <input type="checkbox" name="auto_stop_on_paid" value="1" checked />
                        <span>@tallyLang('tally_sync::app.ageing.auto-stop-badge')</span>
                    </label>
                    <label class="inline-flex items-center gap-2 font-semibold">
                        <input type="hidden" name="is_enabled" value="0" />
                        <input type="checkbox" name="is_enabled" value="1" checked />
                        <span>Rule Enabled</span>
                    </label>
                </div>

                <div class="mt-3 flex justify-end">
                    <button type="submit" class="primary-button min-h-[38px] text-xs!">@tallyLang('tally_sync::app.common.save')</button>
                </div>
            </form>

            <div class="box-shadow rounded-xl bg-white p-4 dark:bg-gray-900">
                <h2 class="mb-3 text-sm font-bold text-gray-900 dark:text-white">Active Rules ({{ $rules->count() }})</h2>
                <div class="space-y-2.5 text-xs">
                    @forelse ($rules as $rule)
                        <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-gray-200 p-3 dark:border-gray-800">
                            <div>
                                <div class="font-bold">{{ $rule->name }}</div>
                                <div class="text-[11px] text-gray-500">
                                    {{ $rule->channel }} &middot; {{ $rule->cadence }} ({{ $rule->offset_days }}d) &middot; {{ $rule->send_time_ist }} IST &middot; {{ $rule->template_locale }}
                                </div>
                            </div>
                            <div class="flex items-center gap-2">
                                <span class="{{ $rule->is_enabled ? 'label-active' : 'label-pending' }}">
                                    {{ $rule->is_enabled ? 'ON' : 'OFF' }}
                                </span>
                                <form method="POST" action="{{ route('admin.tally_sync.reminders.rules.destroy', $rule->id) }}">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="rounded bg-rose-50 px-2.5 py-1 text-[11px] font-bold text-rose-700">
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
