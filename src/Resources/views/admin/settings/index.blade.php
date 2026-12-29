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
            class="box-shadow rounded-xl bg-white p-4 dark:bg-gray-900 sm:p-5"
        >
            @csrf
            <input type="hidden" name="company_id" value="{{ $activeCompany->id }}" />

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
                <div class="min-w-0">
                    <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Min Writable Date</label>
                    <input
                        type="date"
                        name="min_writable_date"
                        value="{{ $activeCompany->min_writable_date?->format('Y-m-d') }}"
                        class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                    />
                </div>

                <div class="min-w-0">
                    <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Round Off Cap (Paise)</label>
                    <input
                        type="number"
                        min="0"
                        max="100000"
                        name="round_off_limit_paise"
                        value="{{ (int) ($writePolicy['round_off_limit_paise'] ?? 100) }}"
                        class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                    />
                </div>

                <div class="min-w-0">
                    <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Daily Digest Email</label>
                    <input
                        type="email"
                        name="digest_email"
                        value="{{ $companySettings['digest_email'] ?? '' }}"
                        placeholder="owner@company.in"
                        class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                    />
                </div>

                <div class="min-w-0">
                    <label class="mb-1 block text-xs font-bold text-gray-700 dark:text-gray-200">Monthly Business Report Email</label>
                    <input
                        type="email"
                        name="monthly_report_email"
                        value="{{ $companySettings['monthly_report_email'] ?? '' }}"
                        placeholder="ca@firm.in"
                        class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                    />
                </div>

                <div class="flex flex-col justify-end gap-2 sm:col-span-2">
                    <label class="inline-flex min-h-[44px] cursor-pointer items-center gap-2.5 text-xs font-semibold md:min-h-[34px]">
                        <input type="hidden" name="is_sandbox" value="0" />
                        <input type="checkbox" name="is_sandbox" value="1" class="h-5 w-5 rounded border-gray-300" @checked($activeCompany->is_sandbox) />
                        <span>Sandbox Mode</span>
                    </label>
                    @if ($isSuperAdmin)
                        <label class="inline-flex min-h-[44px] cursor-pointer items-center gap-2.5 text-xs font-semibold text-rose-700 dark:text-rose-300 md:min-h-[34px]">
                            <input type="hidden" name="allow_cancel_external_vouchers" value="0" />
                            <input
                                type="checkbox"
                                name="allow_cancel_external_vouchers"
                                value="1"
                                class="h-5 w-5 rounded border-rose-300"
                                @checked((bool) ($writePolicy['allow_cancel_external_vouchers'] ?? false))
                            />
                            <span>Allow Cancel External Tally Vouchers (Super Admin)</span>
                        </label>
                    @endif
                </div>
            </div>

            <div class="mt-5 flex justify-end">
                <button type="submit" class="primary-button min-h-[44px] w-full text-xs! sm:w-auto md:min-h-[38px]">
                    @tallyLang('tally_sync::app.common.save')
                </button>
            </div>
        </form>
    @endif
</x-admin::layouts>
