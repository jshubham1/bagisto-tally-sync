<x-admin::layouts>
    <x-slot:title>
        @tallyLang('tally_sync::app.reports.title')
    </x-slot>

    @include('tally_sync::admin.partials.header', [
        'pageTitle' => tally_t('tally_sync::app.reports.title'),
        'pageSubtitle' => tally_t('tally_sync::app.reports.subtitle'),
    ])

    @if (! $activeCompany)
        @include('tally_sync::admin.partials.empty-company')
    @else
        <div class="mb-5 flex flex-wrap items-center justify-between gap-2">
            <div class="text-xs font-semibold text-gray-600 dark:text-gray-300">
                {{ $period['fy_label'] }} ({{ $period['from'] }} &rarr; {{ $period['to'] }})
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <a
                    href="{{ route('admin.tally_sync.reports.export', ['reportType' => 'monthly_business_report', 'format' => 'pdf', 'from' => $period['from'], 'to' => $period['to']]) }}"
                    class="secondary-button inline-flex min-h-[44px] items-center text-xs! md:min-h-[38px]"
                >
                    @tallyLang('tally_sync::app.reports.monthly-business')
                </a>
                <form method="POST" action="{{ route('admin.tally_sync.reports.refresh') }}">
                    @csrf
                    <button type="submit" class="primary-button min-h-[44px] text-xs! md:min-h-[38px]">
                        @tallyLang('tally_sync::app.reports.refresh-now')
                    </button>
                </form>
            </div>
        </div>

        @php
            $canSee = static function (?string $cap) use ($isSuperAdmin, $companyAccess): bool {
                if ($cap === null || $isSuperAdmin) {
                    return true;
                }

                return (bool) ($companyAccess?->getAttribute($cap) ?? false);
            };

            $groups = [
                [
                    'title' => 'tally_sync::app.reports.group-financial',
                    'items' => [
                        ['slug' => 'profit_and_loss', 'label' => 'tally_sync::app.reports.profit-and-loss', 'cap' => 'can_view_pnl', 'snapshot' => true],
                        ['slug' => 'balance_sheet', 'label' => 'tally_sync::app.reports.balance-sheet', 'cap' => 'can_view_balance_sheet', 'snapshot' => true],
                        ['slug' => 'trial_balance', 'label' => 'tally_sync::app.reports.trial-balance', 'cap' => 'can_view_trial_balance', 'snapshot' => true],
                        ['slug' => 'cash_bank', 'label' => 'tally_sync::app.reports.cash-bank', 'cap' => 'can_view_cash_bank', 'snapshot' => false],
                        ['slug' => 'cash_flow', 'label' => 'tally_sync::app.reports.cash-flow', 'cap' => 'can_view_cash_bank', 'snapshot' => true],
                        ['slug' => 'expenses', 'label' => 'tally_sync::app.reports.expenses', 'cap' => null, 'snapshot' => false],
                        ['slug' => 'cost_centre_summary', 'label' => 'tally_sync::app.reports.cost-centre-summary', 'cap' => null, 'snapshot' => true],
                        ['slug' => 'monthly_business_report', 'label' => 'tally_sync::app.reports.monthly-business', 'cap' => null, 'snapshot' => false],
                    ],
                ],
                [
                    'title' => 'tally_sync::app.reports.group-registers',
                    'items' => [
                        ['slug' => 'day_book', 'label' => 'tally_sync::app.reports.day-book', 'cap' => null, 'snapshot' => false],
                        ['slug' => 'voucher_register', 'label' => 'tally_sync::app.reports.voucher-registers', 'cap' => null, 'snapshot' => false],
                        ['slug' => 'bills_receivable', 'label' => 'tally_sync::app.reports.bills-receivable', 'cap' => null, 'snapshot' => true],
                        ['slug' => 'bills_payable', 'label' => 'tally_sync::app.reports.bills-payable', 'cap' => null, 'snapshot' => true],
                    ],
                ],
                [
                    'title' => 'tally_sync::app.reports.group-inventory',
                    'items' => [
                        ['slug' => 'stock_summary', 'label' => 'tally_sync::app.reports.stock-summary', 'cap' => null, 'snapshot' => true],
                        ['slug' => 'godown_summary', 'label' => 'tally_sync::app.reports.godown-summary', 'cap' => null, 'snapshot' => true],
                        ['slug' => 'batch_summary', 'label' => 'tally_sync::app.reports.batch-summary', 'cap' => null, 'snapshot' => true],
                        ['slug' => 'reorder_status', 'label' => 'tally_sync::app.reports.reorder-status', 'cap' => null, 'snapshot' => true],
                        ['slug' => 'pending_sales_orders', 'label' => 'tally_sync::app.reports.pending-sales-orders', 'cap' => null, 'snapshot' => true],
                        ['slug' => 'pending_purchase_orders', 'label' => 'tally_sync::app.reports.pending-purchase-orders', 'cap' => null, 'snapshot' => true],
                    ],
                ],
                [
                    'title' => 'tally_sync::app.reports.group-gst',
                    'items' => [
                        ['slug' => 'gst_summary', 'label' => 'tally_sync::app.reports.gst-summary', 'cap' => null, 'snapshot' => false],
                    ],
                ],
            ];
        @endphp

        <div class="space-y-5">
            @foreach ($groups as $group)
                <div class="box-shadow rounded-xl bg-white p-4 dark:bg-gray-900">
                    <h2 class="mb-3 text-sm font-bold text-gray-900 dark:text-white">
                        @tallyLang($group['title'])
                    </h2>
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        @foreach ($group['items'] as $item)
                            @if ($canSee($item['cap']))
                                @php
                                    $snapMeta = $item['snapshot'] ? ($snapshots[$item['slug']] ?? null) : null;
                                    $isGstCardOnNonGstBook = $item['slug'] === 'gst_summary' && ! empty($isNonGstBook);
                                @endphp
                                <a
                                    href="{{ route('admin.tally_sync.reports.show', ['reportType' => $item['slug'], 'from' => $period['from'], 'to' => $period['to']]) }}"
                                    class="flex min-h-[68px] flex-col justify-between rounded-xl border p-3.5 transition-colors {{ $isGstCardOnNonGstBook ? 'border-amber-300 bg-amber-50 hover:bg-amber-100 dark:border-amber-700 dark:bg-amber-950/40 dark:hover:bg-gray-800' : 'border-gray-200 hover:border-blue-400 hover:bg-blue-50/40 dark:border-gray-800 dark:hover:border-blue-700 dark:hover:bg-gray-800/70' }}"
                                >
                                    <div>
                                        <div class="flex flex-wrap items-center justify-between gap-1.5">
                                            <div class="text-xs font-bold text-gray-900 dark:text-white">
                                                @tallyLang($item['label'])
                                            </div>
                                            @if ($isGstCardOnNonGstBook)
                                                <span class="inline-flex rounded bg-amber-500 px-1.5 py-0.5 text-[10px] font-extrabold uppercase tracking-wider text-white">
                                                    @tallyLang('tally_sync::app.books.non-gst-short')
                                                </span>
                                            @endif
                                        </div>
                                        @if ($isGstCardOnNonGstBook)
                                            <p class="mt-1.5 text-[11px] font-semibold text-amber-900 dark:text-amber-200">
                                                @tallyLang('tally_sync::app.books.reports-gst-non-gst-note')
                                            </p>
                                        @endif
                                    </div>
                                    <div class="mt-2 flex items-center justify-between text-[11px] text-gray-500">
                                        @if ($item['snapshot'])
                                            <span>{{ $snapMeta ? 'Snapshot: '.$snapMeta['fetched_at'] : 'Awaiting snapshot' }}</span>
                                        @else
                                            <span>Live 24x7 SQL</span>
                                        @endif
                                        <span class="font-bold text-blue-600 dark:text-blue-400">&rarr;</span>
                                    </div>
                                </a>
                            @endif
                        @endforeach
                    </div>
                </div>
            @endforeach
        </div>
    @endif
</x-admin::layouts>
