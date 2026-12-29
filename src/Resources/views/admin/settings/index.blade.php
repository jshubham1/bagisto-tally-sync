<x-admin::layouts>
    <x-slot:title>
        @tallyLang('tally_sync::app.setup.power-settings')
    </x-slot>

    @include('tally_sync::admin.partials.header', [
        'pageTitle' => tally_t('tally_sync::app.setup.power-settings'),
        'pageSubtitle' => tally_t('tally_sync::app.setup.subtitle'),
    ])

    @if (! $activeCompany)
        @include('tally_sync::admin.partials.empty-company')
    @else
        <form
            method="POST"
            action="{{ route('admin.tally_sync.settings.update') }}"
            class="box-shadow rounded-xl bg-white p-5 dark:bg-gray-900"
        >
            @csrf
            <input type="hidden" name="company_id" value="{{ $activeCompany->id }}" />

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
                <div>
                    <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Min Writable Date</label>
                    <input
                        type="date"
                        name="min_writable_date"
                        value="{{ $activeCompany->min_writable_date?->format('Y-m-d') }}"
                        class="min-h-[40px] w-full rounded-lg border border-gray-300 bg-white px-3 text-xs dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100"
                    />
                </div>

                <div>
                    <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Round Off Cap (Paise)</label>
                    <input
                        type="number"
                        min="0"
                        max="100000"
                        name="round_off_limit_paise"
                        value="{{ (int) ($writePolicy['round_off_limit_paise'] ?? 100) }}"
                        class="min-h-[40px] w-full rounded-lg border border-gray-300 bg-white px-3 text-xs dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100"
                    />
                </div>

                <div class="flex flex-col justify-end gap-2">
                    <label class="inline-flex items-center gap-2 text-xs font-semibold">
                        <input type="hidden" name="is_sandbox" value="0" />
                        <input type="checkbox" name="is_sandbox" value="1" @checked($activeCompany->is_sandbox) />
                        <span>Sandbox Mode</span>
                    </label>
                    @if ($isSuperAdmin)
                        <label class="inline-flex items-center gap-2 text-xs font-semibold text-rose-700 dark:text-rose-300">
                            <input type="hidden" name="allow_cancel_external_vouchers" value="0" />
                            <input
                                type="checkbox"
                                name="allow_cancel_external_vouchers"
                                value="1"
                                @checked((bool) ($writePolicy['allow_cancel_external_vouchers'] ?? false))
                            />
                            <span>Allow Cancel External Tally Vouchers (Super Admin)</span>
                        </label>
                    @endif
                </div>
            </div>

            <div class="mt-5 flex justify-end">
                <button type="submit" class="primary-button min-h-[40px] text-xs!">
                    @tallyLang('tally_sync::app.common.save')
                </button>
            </div>
        </form>
    @endif
</x-admin::layouts>
