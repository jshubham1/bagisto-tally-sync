<x-admin::layouts>
    <x-slot:title>
        {{ $voucher->voucher_type }} {{ $voucher->voucher_number ?: '#'.$voucher->id }}
    </x-slot>

    @include('tally_sync::admin.partials.header', [
        'pageTitle' => $voucher->voucher_type.' '.($voucher->voucher_number ?: '#'.$voucher->id),
        'pageSubtitle' => ($voucher->party_name ?: '—').' · '.$voucher->voucher_date?->format('d M Y'),
    ])

    <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
        <a
            href="{{ route('admin.tally_sync.vouchers.index') }}"
            class="secondary-button min-h-[40px] text-xs!"
        >
            &larr; @tallyLang('tally_sync::app.common.back')
        </a>

        <div class="flex flex-wrap items-center gap-2">
            @foreach (['tally_classic' => 'Classic PDF', 'modern_gst' => 'Modern GST PDF', 'simple' => 'Simple PDF'] as $tpl => $tplLabel)
                <a
                    href="{{ route('admin.tally_sync.vouchers.pdf', ['id' => $voucher->id, 'template' => $tpl, 'locale' => $uiLocale]) }}"
                    target="_blank"
                    class="secondary-button min-h-[38px] text-xs!"
                >
                    {{ $tplLabel }}
                </a>
            @endforeach

            <a
                href="{{ route('admin.tally_sync.vouchers.thermal', ['id' => $voucher->id, 'width' => 80, 'locale' => $uiLocale]) }}"
                target="_blank"
                class="secondary-button min-h-[38px] text-xs!"
            >
                80mm Slip
            </a>
            <a
                href="{{ route('admin.tally_sync.vouchers.thermal', ['id' => $voucher->id, 'width' => 58, 'locale' => $uiLocale]) }}"
                target="_blank"
                class="secondary-button min-h-[38px] text-xs!"
            >
                58mm Slip
            </a>
            <a
                href="{{ route('admin.tally_sync.vouchers.eway_json', $voucher->id) }}"
                class="primary-button min-h-[38px] text-xs!"
            >
                @tallyLang('tally_sync::app.vouchers.export-eway')
            </a>
        </div>
    </div>

    <div class="mb-5 grid grid-cols-1 gap-4 lg:grid-cols-3">
        <div class="box-shadow rounded-xl bg-white p-4 dark:bg-gray-900 lg:col-span-2">
            <div class="mb-4 grid grid-cols-2 gap-3 text-xs sm:grid-cols-4">
                <div>
                    <div class="text-gray-500">@tallyLang('tally_sync::app.vouchers.col-party')</div>
                    <div class="font-bold text-gray-900 dark:text-white">{{ $voucher->party_name ?: '—' }}</div>
                </div>
                <div>
                    <div class="text-gray-500">@tallyLang('tally_sync::app.vouchers.col-gstin')</div>
                    <div class="font-mono font-semibold">{{ $voucher->party_gstin ?: 'URP' }}</div>
                </div>
                <div>
                    <div class="text-gray-500">Taxable / Tax</div>
                    <div class="font-mono font-semibold">
                        {{ \OpenTally\BagistoTallySync\Support\PaiseFormatter::formatInrDecimal((string) $voucher->taxable_amount) }}
                        /
                        {{ \OpenTally\BagistoTallySync\Support\PaiseFormatter::formatInrDecimal((string) $voucher->tax_amount) }}
                    </div>
                </div>
                <div>
                    <div class="text-gray-500">@tallyLang('tally_sync::app.vouchers.col-amount')</div>
                    <div class="font-mono text-base font-extrabold text-blue-700 dark:text-blue-400">
                        {{ \OpenTally\BagistoTallySync\Support\PaiseFormatter::formatInrDecimal((string) $voucher->total_amount) }}
                    </div>
                </div>
            </div>

            @if ($voucher->lines->isNotEmpty())
                <h3 class="mb-2 text-xs font-bold uppercase text-gray-500">Inventory Lines</h3>
                <div class="mb-4 max-w-full overflow-x-auto">
                    <table class="w-full border-collapse text-left text-xs">
                        <thead>
                            <tr class="border-b border-gray-200 text-gray-500 dark:border-gray-800">
                                <th class="py-2 pr-3">Item</th>
                                <th class="py-2 pr-3">HSN</th>
                                <th class="py-2 pr-3 text-right">Qty</th>
                                <th class="py-2 pr-3 text-right">Rate</th>
                                <th class="py-2 pr-3 text-right">GST %</th>
                                <th class="py-2 text-right">Amount</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                            @foreach ($voucher->lines as $line)
                                <tr>
                                    <td class="py-2 pr-3 font-medium">{{ $line->stock_item_name }}</td>
                                    <td class="py-2 pr-3 font-mono">{{ $line->hsn_code ?: '—' }}</td>
                                    <td class="py-2 pr-3 text-right font-mono">{{ rtrim(rtrim((string) $line->billed_qty, '0'), '.') }} {{ $line->unit }}</td>
                                    <td class="py-2 pr-3 text-right font-mono">{{ $line->rate }}</td>
                                    <td class="py-2 pr-3 text-right font-mono">{{ $line->gst_rate }}%</td>
                                    <td class="py-2 text-right font-mono font-bold">{{ \OpenTally\BagistoTallySync\Support\PaiseFormatter::formatInrDecimal((string) $line->amount) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            <h3 class="mb-2 text-xs font-bold uppercase text-gray-500">Accounting Ledger Entries (Dr / Cr)</h3>
            <div class="max-w-full overflow-x-auto">
                <table class="w-full border-collapse text-left text-xs">
                    <thead>
                        <tr class="border-b border-gray-200 text-gray-500 dark:border-gray-800">
                            <th class="py-2 pr-3">Ledger</th>
                            <th class="py-2 text-right">Amount</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                        @foreach ($voucher->ledgerEntries as $entry)
                            <tr>
                                <td class="py-2 pr-3 font-medium">{{ $entry->ledger_name }}</td>
                                <td class="py-2 text-right font-mono font-bold">
                                    {{ \OpenTally\BagistoTallySync\Support\SignPresenter::presentFromDecimal((string) $entry->signed_amount) }}
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($voucher->narration)
                <div class="mt-4 rounded-lg bg-gray-50 p-3 text-xs text-gray-700 dark:bg-gray-800 dark:text-gray-200">
                    <strong>Narration:</strong> {{ $voucher->narration }}
                </div>
            @endif
        </div>

        <div class="flex flex-col gap-4">
            <div class="box-shadow rounded-xl bg-white p-4 dark:bg-gray-900">
                <h3 class="mb-3 text-sm font-bold text-gray-900 dark:text-white">
                    @tallyLang('tally_sync::app.vouchers.share-invoice')
                </h3>
                <form
                    method="POST"
                    action="{{ route('admin.tally_sync.vouchers.share', $voucher->id) }}"
                    class="space-y-2.5"
                >
                    @csrf
                    <select
                        name="channel"
                        class="min-h-[38px] w-full rounded-lg border border-gray-300 bg-white px-3 text-xs dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100"
                    >
                        <option value="whatsapp_wa_me">WhatsApp (wa.me)</option>
                        <option value="whatsapp_cloud">WhatsApp Cloud API</option>
                        <option value="email">Email</option>
                    </select>
                    <input
                        type="text"
                        name="recipient"
                        value="{{ $partyLedger?->mobile ?? $partyLedger?->email ?? '' }}"
                        placeholder="Phone or Email"
                        class="min-h-[38px] w-full rounded-lg border border-gray-300 bg-white px-3 text-xs dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100"
                    />
                    <select
                        name="locale"
                        class="min-h-[38px] w-full rounded-lg border border-gray-300 bg-white px-3 text-xs dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100"
                    >
                        <option value="en" @selected($uiLocale === 'en')>EN</option>
                        <option value="hi_Latn" @selected($uiLocale === 'hi_Latn')>Hinglish</option>
                        <option value="hi_IN" @selected($uiLocale === 'hi_IN')>हिन्दी</option>
                    </select>
                    <button type="submit" class="primary-button min-h-[40px] w-full text-xs!">
                        @tallyLang('tally_sync::app.vouchers.share-invoice')
                    </button>
                </form>
            </div>

            @if (! $voucher->is_cancelled && bouncer()->hasPermission('tally_sync.vouchers.cancel'))
                <div class="box-shadow rounded-xl border border-rose-200 bg-white p-4 dark:border-rose-900 dark:bg-gray-900">
                    <h3 class="mb-2 text-sm font-bold text-rose-700 dark:text-rose-300">
                        @tallyLang('tally_sync::app.vouchers.cancel-safe')
                    </h3>
                    <p class="mb-3 text-[11px] text-gray-500">
                        Queues full-body ACTION="Cancel" (Alt+X equivalent). Preserves GST invoice numbering with zero deletion.
                    </p>
                    <form
                        method="POST"
                        action="{{ route('admin.tally_sync.vouchers.cancel', $voucher->id) }}"
                        class="space-y-2"
                    >
                        @csrf
                        <input
                            type="text"
                            name="reason"
                            placeholder="Cancellation reason"
                            class="min-h-[38px] w-full rounded-lg border border-gray-300 bg-white px-3 text-xs dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100"
                        />
                        <button
                            type="submit"
                            class="min-h-[40px] w-full cursor-pointer rounded-lg bg-rose-600 px-3 text-xs font-bold text-white hover:bg-rose-700"
                        >
                            @tallyLang('tally_sync::app.vouchers.cancel-safe')
                        </button>
                    </form>

                    @if ($allowExternalCancel)
                        <form
                            method="POST"
                            action="{{ route('admin.tally_sync.vouchers.cancel_external', $voucher->id) }}"
                            class="mt-3 border-t border-rose-100 pt-3 dark:border-rose-900"
                        >
                            @csrf
                            <input type="hidden" name="reason" value="Super Admin external voucher reversal" />
                            <button
                                type="submit"
                                class="min-h-[38px] w-full cursor-pointer rounded-lg border border-rose-400 bg-rose-50 px-3 text-xs font-bold text-rose-800 hover:bg-rose-100"
                            >
                                @tallyLang('tally_sync::app.vouchers.cancel-external')
                            </button>
                        </form>
                    @endif
                </div>
            @endif
        </div>
    </div>
</x-admin::layouts>
