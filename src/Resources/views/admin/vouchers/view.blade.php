<x-admin::layouts>
    <x-slot:title>
        {{ $voucher->voucher_type }} {{ $voucher->voucher_number ?: '#'.$voucher->id }}
    </x-slot>

    @include('tally_sync::admin.partials.header', [
        'pageTitle' => $voucher->voucher_type.' '.($voucher->voucher_number ?: '#'.$voucher->id),
        'pageSubtitle' => ($voucher->party_name ?: '—').' · '.$voucher->voucher_date?->format('d M Y'),
    ])

    @include('tally_sync::admin.partials.whatsapp-banner')

    <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
        <a
            href="{{ route('admin.tally_sync.vouchers.index') }}"
            class="secondary-button inline-flex min-h-[44px] items-center text-xs! md:min-h-[38px]"
        >
            &larr; @tallyLang('tally_sync::app.common.back')
        </a>

        <div class="flex flex-wrap items-center gap-2">
            @foreach (['tally_classic' => 'Classic PDF', 'modern_gst' => ! empty($isNonGstBook) ? 'Modern PDF' : 'Modern GST PDF', 'simple' => 'Simple PDF'] as $tpl => $tplLabel)
                <a
                    href="{{ route('admin.tally_sync.vouchers.pdf', ['id' => $voucher->id, 'template' => $tpl, 'locale' => $uiLocale]) }}"
                    target="_blank"
                    class="secondary-button inline-flex min-h-[44px] items-center text-xs! md:min-h-[38px]"
                >
                    {{ $tplLabel }}
                </a>
            @endforeach

            <a
                href="{{ route('admin.tally_sync.vouchers.thermal', ['id' => $voucher->id, 'width' => 80, 'locale' => $uiLocale]) }}"
                target="_blank"
                class="secondary-button inline-flex min-h-[44px] items-center text-xs! md:min-h-[38px]"
            >
                80mm Slip
            </a>
            <a
                href="{{ route('admin.tally_sync.vouchers.thermal', ['id' => $voucher->id, 'width' => 58, 'locale' => $uiLocale]) }}"
                target="_blank"
                class="secondary-button inline-flex min-h-[44px] items-center text-xs! md:min-h-[38px]"
            >
                58mm Slip
            </a>
            @if (empty($isNonGstBook))
                <a
                    href="{{ route('admin.tally_sync.vouchers.eway_json', $voucher->id) }}"
                    class="primary-button inline-flex min-h-[44px] items-center text-xs! md:min-h-[38px]"
                >
                    @tallyLang('tally_sync::app.vouchers.export-eway')
                </a>
            @endif
        </div>
    </div>

    <div class="mb-5 grid grid-cols-1 gap-4 lg:grid-cols-3">
        <div class="box-shadow min-w-0 rounded-xl bg-white p-4 dark:bg-gray-900 lg:col-span-2">
            <div class="mb-4 grid grid-cols-1 gap-3 text-xs sm:grid-cols-2 lg:grid-cols-4">
                <div class="min-w-0">
                    <div class="text-gray-500">@tallyLang('tally_sync::app.vouchers.col-party')</div>
                    <div class="truncate font-bold text-gray-900 dark:text-white">{{ $voucher->party_name ?: '—' }}</div>
                </div>
                <div class="min-w-0">
                    <div class="text-gray-500">@tallyLang('tally_sync::app.vouchers.col-gstin')</div>
                    <div class="font-mono font-semibold">{{ $voucher->party_gstin ?: 'URP' }}</div>
                </div>
                <div class="min-w-0">
                    <div class="text-gray-500">Taxable / Tax</div>
                    <div class="font-mono font-semibold">
                        @if (! empty($purchaseCostRedacted))
                            @tallyLang('tally_sync::app.common.restricted')
                        @else
                            {{ \OpenTally\BagistoTallySync\Support\PaiseFormatter::formatInrDecimal((string) $voucher->taxable_amount) }}
                            /
                            {{ \OpenTally\BagistoTallySync\Support\PaiseFormatter::formatInrDecimal((string) $voucher->tax_amount) }}
                        @endif
                    </div>
                </div>
                <div class="min-w-0">
                    <div class="text-gray-500">@tallyLang('tally_sync::app.vouchers.col-amount')</div>
                    <div class="font-mono text-base font-extrabold text-blue-700 dark:text-blue-400">
                        {{ ! empty($purchaseCostRedacted) ? tally_t('tally_sync::app.common.restricted') : \OpenTally\BagistoTallySync\Support\PaiseFormatter::formatInrDecimal((string) $voucher->total_amount) }}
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
                                    <td class="py-2 pr-3 text-right font-mono">{{ rtrim(rtrim((string) $line->billed_qty, '0'), '.') ?: '0' }} {{ $line->unit }}</td>
                                    <td class="py-2 pr-3 text-right font-mono">{{ $line->rate === null ? tally_t('tally_sync::app.common.restricted') : $line->rate }}</td>
                                    <td class="py-2 pr-3 text-right font-mono">{{ $line->gst_rate }}%</td>
                                    <td class="py-2 text-right font-mono font-bold">
                                        {{ $line->amount === null ? tally_t('tally_sync::app.common.restricted') : \OpenTally\BagistoTallySync\Support\PaiseFormatter::formatInrDecimal((string) $line->amount) }}
                                    </td>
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
                                    {{ $entry->signed_amount === null ? tally_t('tally_sync::app.common.restricted') : \OpenTally\BagistoTallySync\Support\SignPresenter::presentFromDecimal((string) $entry->signed_amount) }}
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

        <div class="flex min-w-0 flex-col gap-4">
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
                        class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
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
                        class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                    />
                    <select
                        name="locale"
                        class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                    >
                        <option value="en" @selected($uiLocale === 'en')>EN</option>
                        <option value="hi_Latn" @selected($uiLocale === 'hi_Latn')>Hinglish</option>
                        <option value="hi_IN" @selected($uiLocale === 'hi_IN')>हिन्दी</option>
                    </select>
                    <button
                        type="submit"
                        class="inline-flex min-h-[44px] w-full cursor-pointer items-center justify-center rounded-lg bg-emerald-600 px-4 text-xs font-bold text-white hover:bg-emerald-700 md:min-h-[40px]"
                    >
                        @tallyLang('tally_sync::app.vouchers.share-invoice')
                    </button>
                </form>

                @if (! empty($publicPdfUrl))
                    <div class="mt-3 border-t border-gray-100 pt-3 dark:border-gray-800">
                        <a
                            href="{{ $publicPdfUrl }}"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="secondary-button inline-flex min-h-[44px] w-full items-center justify-center text-xs! md:min-h-[38px]"
                        >
                            @tallyLang('tally_sync::app.common.public-pdf-link') (72h)
                        </a>
                    </div>
                @endif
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
                        class="space-y-2.5"
                    >
                        @csrf
                        <input
                            type="text"
                            name="reason"
                            placeholder="Cancellation reason"
                            class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                        />
                        <button
                            type="submit"
                            class="min-h-[44px] w-full cursor-pointer rounded-lg bg-red-600 px-3 text-xs font-bold text-white hover:bg-red-700 md:min-h-[40px]"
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
                                class="min-h-[44px] w-full cursor-pointer rounded-lg border border-rose-400 bg-rose-50 px-3 text-xs font-bold text-rose-800 hover:bg-rose-100 md:min-h-[38px]"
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
