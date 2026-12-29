<x-admin::layouts>
    <x-slot:title>
        @tallyLang('tally_sync::app.vouchers.title')
    </x-slot>

    @include('tally_sync::admin.partials.header', [
        'pageTitle' => tally_t('tally_sync::app.vouchers.title'),
        'pageSubtitle' => tally_t('tally_sync::app.vouchers.subtitle'),
    ])

    @if (! $activeCompany)
        @include('tally_sync::admin.partials.empty-company')
    @else
        <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
            <div class="flex flex-wrap items-center gap-1.5">
                @foreach ([
                    '' => 'tally_sync::app.common.all',
                    'paid' => 'tally_sync::app.vouchers.filter-paid',
                    'unpaid' => 'tally_sync::app.vouchers.filter-unpaid',
                    'overdue' => 'tally_sync::app.vouchers.filter-overdue',
                    'shared' => 'tally_sync::app.vouchers.filter-shared',
                    'pending_sync' => 'tally_sync::app.vouchers.filter-pending-sync',
                    'optional' => 'tally_sync::app.vouchers.filter-optional',
                    'cancelled' => 'tally_sync::app.vouchers.filter-cancelled',
                ] as $val => $labelKey)
                    <a
                        href="{{ route('admin.tally_sync.vouchers.index', array_filter(['status_filter' => $val, 'voucher_type_parent' => $voucherTypeFilter])) }}"
                        class="inline-flex min-h-[44px] items-center rounded-full border px-3.5 text-xs font-semibold md:min-h-[38px] {{ $statusFilter === $val ? 'border-blue-600 bg-blue-600 text-white' : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200' }}"
                    >
                        @tallyLang($labelKey)
                    </a>
                @endforeach
            </div>

            <div class="flex flex-wrap items-center gap-2">
                @if (bouncer()->hasPermission('tally_sync.vouchers.create'))
                    <a
                        href="{{ route('admin.tally_sync.vouchers.create') }}"
                        class="primary-button inline-flex min-h-[44px] items-center text-xs! md:min-h-[38px]"
                    >
                        + @tallyLang('tally_sync::app.vouchers.create-entry')
                    </a>
                @endif
                @if (bouncer()->hasPermission('tally_sync.quotations'))
                    <a
                        href="{{ route('admin.tally_sync.quotations.index') }}"
                        class="secondary-button inline-flex min-h-[44px] items-center text-xs! md:min-h-[38px]"
                    >
                        @tallyLang('tally_sync::app.vouchers.quotations-tab')
                    </a>
                @endif
                @if (bouncer()->hasPermission('tally_sync.vouchers.approve'))
                    <a
                        href="{{ route('admin.tally_sync.approvals.index') }}"
                        class="secondary-button inline-flex min-h-[44px] items-center text-xs! md:min-h-[38px]"
                    >
                        @tallyLang('tally_sync::app.vouchers.approvals-tab')
                    </a>
                @endif
            </div>
        </div>

        <form
            method="GET"
            action="{{ route('admin.tally_sync.vouchers.index') }}"
            class="mb-4 flex flex-wrap items-center gap-2"
        >
            @if ($statusFilter !== '')
                <input type="hidden" name="status_filter" value="{{ $statusFilter }}" />
            @endif
            <select
                name="voucher_type_parent"
                onchange="this.form.submit()"
                class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base font-semibold sm:w-auto dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100 md:min-h-[38px] md:text-xs"
            >
                <option value="">@tallyLang('tally_sync::app.common.all') @tallyLang('tally_sync::app.vouchers.col-type')</option>
                @foreach ($voucherTypes as $type)
                    <option
                        value="{{ $type }}"
                        @selected($voucherTypeFilter === $type)
                    >
                        @tallyLang("tally_sync::app.vouchers.types.{$type}")
                    </option>
                @endforeach
            </select>
        </form>

        <div class="box-shadow rounded-xl bg-white p-4 dark:bg-gray-900">
            <x-admin::datagrid
                :src="route('admin.tally_sync.vouchers.index', array_filter(['status_filter' => $statusFilter, 'voucher_type_parent' => $voucherTypeFilter]))"
            />
        </div>
    @endif
</x-admin::layouts>
