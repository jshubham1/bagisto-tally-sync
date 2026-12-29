<x-admin::layouts>
    <x-slot:title>
        @tallyLang('tally_sync::app.stock.movement-title') — {{ $item->name }}
    </x-slot>

    @include('tally_sync::admin.partials.header', [
        'pageTitle' => $item->name,
        'pageSubtitle' => tally_t('tally_sync::app.stock.movement-title').' · HSN '.($item->hsn_code ?: '—').' · Closing Qty '.$item->closing_qty,
    ])

    <div class="mb-4">
        <a
            href="{{ route('admin.tally_sync.stock.index') }}"
            class="secondary-button inline-flex min-h-[44px] items-center text-xs! md:min-h-[38px]"
        >
            &larr; @tallyLang('tally_sync::app.common.back')
        </a>
    </div>

    <div class="box-shadow rounded-xl bg-white p-4 dark:bg-gray-900">
        <div class="max-w-full overflow-x-auto">
            <table class="w-full border-collapse text-left text-xs">
                <thead>
                    <tr class="border-b border-gray-200 text-gray-500 dark:border-gray-800">
                        <th class="py-2 pr-3">Date</th>
                        <th class="py-2 pr-3">Voucher</th>
                        <th class="py-2 pr-3">Party</th>
                        <th class="py-2 pr-3">Godown / Batch</th>
                        <th class="py-2 pr-3 text-right">Qty</th>
                        <th class="py-2 pr-3 text-right">Rate</th>
                        <th class="py-2 text-right">Amount</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                    @forelse ($movements as $row)
                        <tr>
                            <td class="py-2 pr-3 font-mono">{{ $row->voucher_date }}</td>
                            <td class="py-2 pr-3">
                                <a href="{{ route('admin.tally_sync.vouchers.view', $row->voucher_id) }}" class="font-semibold text-blue-600 hover:underline">
                                    {{ $row->voucher_type }} {{ $row->voucher_number ?: '#'.$row->voucher_id }}
                                </a>
                            </td>
                            <td class="py-2 pr-3">{{ $row->party_name ?: '—' }}</td>
                            <td class="py-2 pr-3 text-gray-500">{{ $row->godown_name ?: 'Main' }} {{ $row->batch_name ? '/ '.$row->batch_name : '' }}</td>
                            <td class="py-2 pr-3 text-right font-mono">{{ rtrim(rtrim((string) $row->billed_qty, '0'), '.') ?: '0' }} {{ $row->unit }}</td>
                            <td class="py-2 pr-3 text-right font-mono">{{ $row->rate === null ? tally_t('tally_sync::app.common.restricted') : $row->rate }}</td>
                            <td class="py-2 text-right font-mono font-bold">
                                {{ $row->amount === null ? tally_t('tally_sync::app.common.restricted') : \OpenTally\BagistoTallySync\Support\PaiseFormatter::formatInrDecimal((string) $row->amount) }}
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="py-6 text-center text-gray-400">—</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</x-admin::layouts>
