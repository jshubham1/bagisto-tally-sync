@php
    $waUrl = session('tally_wa_me_url');
    $publicPdf = session('tally_public_pdf_url');
    $reminderResults = is_array(session('tally_reminder_results')) ? session('tally_reminder_results') : [];
    $waResults = array_values(array_filter(
        $reminderResults,
        static fn ($row): bool => is_array($row) && is_string($row['wa_me_url'] ?? null) && $row['wa_me_url'] !== ''
    ));
@endphp

@if ((is_string($waUrl) && $waUrl !== '') || $waResults !== [])
    <div class="mb-4 rounded-xl border border-emerald-300 bg-emerald-50 p-4 dark:border-emerald-800 dark:bg-emerald-950/50">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div class="w-full min-w-0 sm:w-auto sm:flex-1">
                <div class="text-xs font-extrabold uppercase tracking-wide text-emerald-900 dark:text-emerald-200">
                    @tallyLang('tally_sync::app.ageing.whatsapp-ready')
                </div>
                @if (count($waResults) > 1)
                    <p class="mt-0.5 text-xs text-emerald-800 dark:text-emerald-300">
                        {{ count($waResults) }} WhatsApp launch links prepared. Tap each customer below to open WhatsApp.
                    </p>
                @endif
            </div>

            <div class="flex w-full flex-wrap items-center gap-2 sm:w-auto">
                @if (is_string($waUrl) && $waUrl !== '' && count($waResults) <= 1)
                    <a
                        href="{{ $waUrl }}"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="inline-flex min-h-[44px] w-full items-center justify-center rounded-lg bg-emerald-600 px-4 text-center text-xs font-bold text-white shadow-xs transition-colors hover:bg-green-600 sm:w-auto"
                    >
                        @tallyLang('tally_sync::app.common.open-whatsapp') &rarr;
                    </a>
                @endif

                @if (is_string($publicPdf) && $publicPdf !== '')
                    <a
                        href="{{ $publicPdf }}"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="secondary-button inline-flex min-h-[44px] w-full items-center justify-center text-xs! sm:w-auto"
                    >
                        @tallyLang('tally_sync::app.common.public-pdf-link')
                    </a>
                @endif
            </div>
        </div>

        @if (count($waResults) > 1)
            <div class="mt-3 flex flex-wrap gap-2 border-t border-emerald-200 pt-3 dark:border-emerald-800">
                @foreach ($waResults as $res)
                    <a
                        href="{{ $res['wa_me_url'] }}"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="inline-flex min-h-[44px] items-center justify-center rounded-lg bg-emerald-600 px-3.5 text-xs font-bold text-white shadow-xs transition-colors hover:bg-emerald-700"
                    >
                        {{ $res['party_name'] ?? 'Customer' }} &mdash; @tallyLang('tally_sync::app.common.open-whatsapp') &rarr;
                    </a>
                @endforeach
            </div>
        @endif
    </div>
@endif
