<x-admin::layouts>
    <x-slot:title>
        @tallyLang('tally_sync::app.parties.title')
    </x-slot>

    @include('tally_sync::admin.partials.header', [
        'pageTitle' => tally_t('tally_sync::app.parties.title'),
        'pageSubtitle' => tally_t('tally_sync::app.parties.subtitle'),
    ])

    @if (! $activeCompany)
        @include('tally_sync::admin.partials.empty-company')
    @else
        <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
            <div class="flex flex-wrap items-center gap-1.5">
                @foreach ([
                    '' => 'All Ledgers',
                    'sundry_debtors' => 'Customers (Debtors)',
                    'sundry_creditors' => 'Suppliers (Creditors)',
                    'cash_bank' => 'Cash & Bank',
                ] as $grp => $lbl)
                    <a
                        href="{{ route('admin.tally_sync.parties.index', array_filter(['primary_group' => $grp])) }}"
                        class="inline-flex min-h-[44px] items-center rounded-full border px-3.5 text-xs font-semibold md:min-h-[38px] {{ $primaryGroup === $grp && ! $favouritesOnly ? 'border-blue-600 bg-blue-600 text-white' : 'border-gray-300 bg-white text-gray-700 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200' }}"
                    >
                        {{ $lbl }}
                    </a>
                @endforeach
                <a
                    href="{{ route('admin.tally_sync.parties.index', ['favourites_only' => 1]) }}"
                    class="inline-flex min-h-[44px] items-center rounded-full border px-3.5 text-xs font-semibold md:min-h-[38px] {{ $favouritesOnly ? 'border-amber-500 bg-amber-500 text-white' : 'border-gray-300 bg-white text-gray-700 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200' }}"
                >
                    &#9733; Favourites
                </a>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <a href="{{ route('admin.tally_sync.receivables.index', ['bill_type' => 'receivable']) }}" class="secondary-button inline-flex min-h-[44px] items-center text-xs! md:min-h-[38px]">
                    @tallyLang('tally_sync::app.parties.receivables-tab')
                </a>
                <a href="{{ route('admin.tally_sync.receivables.index', ['bill_type' => 'payable']) }}" class="secondary-button inline-flex min-h-[44px] items-center text-xs! md:min-h-[38px]">
                    @tallyLang('tally_sync::app.parties.payables-tab')
                </a>
                @if (bouncer()->hasPermission('tally_sync.reminders'))
                    <a href="{{ route('admin.tally_sync.reminders.index') }}" class="primary-button inline-flex min-h-[44px] items-center text-xs! md:min-h-[38px]">
                        @tallyLang('tally_sync::app.parties.reminders-tab')
                    </a>
                @endif
            </div>
        </div>

        <div class="box-shadow rounded-xl bg-white p-4 dark:bg-gray-900">
            <x-admin::datagrid
                :src="route('admin.tally_sync.parties.index', array_filter(['primary_group' => $primaryGroup, 'favourites_only' => $favouritesOnly ? 1 : null]))"
            />
        </div>
    @endif
</x-admin::layouts>
