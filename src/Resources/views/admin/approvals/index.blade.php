<x-admin::layouts>
    <x-slot:title>
        @tallyLang('tally_sync::app.vouchers.approvals-tab')
    </x-slot>

    @include('tally_sync::admin.partials.header', [
        'pageTitle' => tally_t('tally_sync::app.vouchers.approvals-tab'),
        'pageSubtitle' => 'Maker-Checker review queue and failed outbox recovery.',
    ])

    @if (! $activeCompany)
        @include('tally_sync::admin.partials.empty-company')
    @else
        @if ($awaitingJobs->isNotEmpty())
            <div class="mb-5 space-y-3">
                @foreach ($awaitingJobs as $job)
                    <div class="box-shadow flex flex-col gap-3 rounded-xl border border-amber-200 bg-white p-4 dark:border-amber-900 dark:bg-gray-900 sm:flex-row sm:items-center sm:justify-between">
                        <div class="w-full min-w-0 text-xs sm:w-auto sm:flex-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="font-mono font-bold">#{{ $job->id }}</span>
                                <span class="label-pending">{{ strtoupper((string) $job->entity_type) }}</span>
                                <span class="text-gray-500">{{ $job->voucher_date?->format('Y-m-d') }} &middot; {{ $job->posting_mode }}</span>
                            </div>
                            <div class="mt-1 truncate text-gray-600 dark:text-gray-300">
                                {{ $job->payload_json['party_name'] ?? $job->remote_id }}
                                @if ($job->createdBy)
                                    &middot; Maker: {{ $job->createdBy->name }}
                                @endif
                            </div>
                        </div>

                        <div class="flex w-full flex-wrap items-center gap-2 sm:w-auto">
                            <form method="POST" action="{{ route('admin.tally_sync.approvals.approve', $job->id) }}" class="w-full sm:w-auto">
                                @csrf
                                <button type="submit" class="primary-button min-h-[44px] w-full text-xs! sm:w-auto md:min-h-[38px]">
                                    @tallyLang('tally_sync::app.vouchers.approve-btn')
                                </button>
                            </form>
                            <form
                                method="POST"
                                action="{{ route('admin.tally_sync.approvals.reject', $job->id) }}"
                                class="flex w-full flex-wrap items-center gap-2 sm:w-auto"
                            >
                                @csrf
                                <input
                                    type="text"
                                    name="reason"
                                    required
                                    placeholder="Rejection reason"
                                    class="min-h-[44px] w-full min-w-0 flex-1 rounded-lg border border-gray-300 bg-white px-3 text-base sm:w-auto dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                                />
                                <button
                                    type="submit"
                                    class="min-h-[44px] w-full cursor-pointer rounded-lg bg-red-600 px-3.5 text-xs font-bold text-white hover:bg-red-700 sm:w-auto md:min-h-[38px]"
                                >
                                    @tallyLang('tally_sync::app.vouchers.reject-btn')
                                </button>
                            </form>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif

        @if ($retryableJobs->isNotEmpty())
            <div class="mb-5 space-y-2">
                @foreach ($retryableJobs as $job)
                    <div class="box-shadow flex flex-col gap-3 rounded-xl border border-rose-200 bg-white p-3.5 text-xs dark:border-rose-900 dark:bg-gray-900 sm:flex-row sm:items-center sm:justify-between">
                        <div class="w-full min-w-0 sm:w-auto sm:flex-1">
                            <span class="font-mono font-bold">#{{ $job->id }}</span>
                            <span class="ml-2 label-canceled">{{ strtoupper((string) $job->status) }}</span>
                            <span class="ml-2 text-gray-600 dark:text-gray-300">{{ $job->error_code }} {{ $job->error_message }}</span>
                        </div>
                        <form method="POST" action="{{ route('admin.tally_sync.approvals.retry', $job->id) }}" class="w-full sm:w-auto">
                            @csrf
                            <button type="submit" class="secondary-button min-h-[44px] w-full text-xs! sm:w-auto md:min-h-[38px]">
                                @tallyLang('tally_sync::app.vouchers.retry-btn')
                            </button>
                        </form>
                    </div>
                @endforeach
            </div>
        @endif

        <div class="box-shadow rounded-xl bg-white p-4 dark:bg-gray-900">
            <x-admin::datagrid :src="route('admin.tally_sync.approvals.index')" />
        </div>
    @endif
</x-admin::layouts>
