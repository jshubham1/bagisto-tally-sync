@if (! empty($isSandbox))
    <div class="mb-4 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-amber-300 bg-amber-50 px-4 py-2.5 text-xs font-bold text-amber-900 dark:border-amber-700 dark:bg-amber-950/60 dark:text-amber-200">
        <div class="flex flex-wrap items-center gap-2">
            <span class="inline-flex rounded bg-amber-500 px-2 py-0.5 text-[10px] font-extrabold uppercase tracking-wider text-white">SANDBOX</span>
            <span>@tallyLang('tally_sync::app.safety.sandbox-banner')</span>
        </div>
        @if ($activeCompany)
            <span class="font-mono text-[11px] opacity-80">{{ $activeCompany->name }} (#{{ $activeCompany->company_number }})</span>
        @endif
    </div>
@endif

@if ($activeCompany && ! empty($isNonGstBook))
    <div class="mb-4 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-amber-300 bg-amber-50 px-4 py-2 text-xs font-semibold text-amber-900 dark:border-amber-700 dark:bg-amber-950/60 dark:text-amber-200">
        <div class="flex flex-wrap items-center gap-2">
            <span class="inline-flex rounded bg-amber-500 px-2 py-0.5 text-[10px] font-extrabold uppercase tracking-wider text-white">
                @tallyLang('tally_sync::app.books.non-gst-short')
            </span>
            <span>@tallyLang('tally_sync::app.books.non-gst-banner')</span>
        </div>
        <span class="font-mono text-[11px] opacity-80">
            {{ $activeCompany->name }}@if (! empty($sourcePort)) &middot; @tallyLang('tally_sync::app.books.port', ['port' => $sourcePort])@endif
        </span>
    </div>
@endif

<div class="mb-5 flex flex-col gap-3">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
        <div class="w-full min-w-0 sm:w-auto sm:flex-1">
            <div class="flex flex-wrap items-center gap-2">
                <h1 class="text-xl font-bold text-gray-900 dark:text-white sm:text-2xl">
                    {{ $pageTitle ?? tally_t('tally_sync::app.dashboard.title') }}
                </h1>

                @if ($activeCompany)
                    <span
                        class="inline-flex flex-wrap items-center gap-1.5 rounded-full border px-2.5 py-1 text-[11px] font-bold {{ ! empty($isNonGstBook) ? 'border-amber-300 bg-amber-50 text-amber-900 dark:border-amber-700 dark:bg-amber-950/60 dark:text-amber-200' : 'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-900/60 dark:bg-emerald-950/50 dark:text-emerald-200' }}"
                    >
                        <span class="h-2 w-2 shrink-0 rounded-full {{ ! empty($isNonGstBook) ? 'bg-amber-500' : 'bg-emerald-600' }}"></span>
                        <span>
                            @if (! empty($isNonGstBook))
                                @tallyLang('tally_sync::app.books.non-gst-badge')
                            @else
                                @tallyLang('tally_sync::app.books.gst-badge')
                            @endif
                        </span>
                        @if (! empty($sourcePort))
                            <span class="font-mono opacity-75">&middot; @tallyLang('tally_sync::app.books.port', ['port' => $sourcePort])</span>
                        @endif
                    </span>
                @endif

                <span class="inline-flex flex-wrap items-center gap-1.5 rounded-full border px-2.5 py-1 text-[11px] font-semibold {{ $freshness['pill_class'] }}">
                    <span class="h-2 w-2 shrink-0 rounded-full {{ $freshness['dot_class'] }}"></span>
                    <span>{{ $freshness['label'] }}</span>
                    <span class="opacity-75">&middot; {{ $freshness['last_synced_text'] }}</span>
                </span>
            </div>

            @if (! empty($pageSubtitle))
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-300">
                    {{ $pageSubtitle }}
                </p>
            @endif
        </div>

        <div class="flex w-full flex-wrap items-center gap-2 sm:w-auto">
            @if (! empty($showCompanySwitcher))
                @if ($accessibleCompanies->count() <= 4)
                    <div
                        id="tally-company-switcher"
                        role="group"
                        aria-label="@tallyLang('tally_sync::app.setup.company-switcher')"
                        class="flex w-full flex-wrap items-center gap-1.5 sm:w-auto"
                    >
                        @foreach ($accessibleCompanies as $co)
                            @php
                                $isActiveCo = $activeCompany && (int) $activeCompany->id === (int) $co->id;
                                $coIsNonGst = $co->isNonGstBook();
                                $coPort = $co->sourcePort();
                                $btnClass = $isActiveCo
                                    ? ($coIsNonGst
                                        ? 'border-amber-500 bg-amber-500 text-white shadow-xs'
                                        : 'border-emerald-600 bg-emerald-600 text-white shadow-xs')
                                    : 'border-gray-300 bg-white text-gray-800 hover:bg-gray-100 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100 dark:hover:bg-gray-800';
                                $tagClass = $isActiveCo
                                    ? 'bg-white/20 text-white'
                                    : ($coIsNonGst
                                        ? 'bg-amber-100 text-amber-800 dark:bg-amber-950/60 dark:text-amber-200'
                                        : 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-200');
                            @endphp
                            <form
                                method="POST"
                                action="{{ route('admin.tally_sync.preferences.company') }}"
                                class="inline-flex max-w-full flex-1 sm:flex-none"
                            >
                                @csrf
                                <input
                                    type="hidden"
                                    name="company_id"
                                    value="{{ $co->id }}"
                                />
                                <button
                                    type="submit"
                                    aria-pressed="{{ $isActiveCo ? 'true' : 'false' }}"
                                    class="inline-flex min-h-[44px] w-full max-w-full cursor-pointer items-center justify-between gap-2 rounded-lg border px-3 py-1.5 text-left text-xs font-bold transition-colors sm:w-auto md:min-h-[36px] {{ $btnClass }}"
                                >
                                    <span class="truncate">{{ $co->name }}{{ $co->is_sandbox ? ' [SANDBOX]' : '' }}</span>
                                    <span class="inline-flex shrink-0 items-center gap-1 rounded px-1.5 py-0.5 text-[10px] font-extrabold uppercase tracking-wider {{ $tagClass }}">
                                        @if ($coIsNonGst)
                                            @tallyLang('tally_sync::app.books.non-gst-short')
                                        @else
                                            @tallyLang('tally_sync::app.books.gst-short')
                                        @endif
                                        @if ($coPort)
                                            <span class="font-mono">:{{ $coPort }}</span>
                                        @endif
                                    </span>
                                </button>
                            </form>
                        @endforeach
                    </div>
                @else
                    <form
                        method="POST"
                        action="{{ route('admin.tally_sync.preferences.company') }}"
                        class="flex w-full items-center gap-1.5 sm:w-auto"
                    >
                        @csrf
                        <label
                            for="tally-company-switcher"
                            class="sr-only"
                        >
                            @tallyLang('tally_sync::app.setup.company-switcher')
                        </label>
                        <select
                            id="tally-company-switcher"
                            name="company_id"
                            onchange="this.form.submit()"
                            class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base font-semibold text-gray-800 sm:w-auto dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100 md:min-h-[36px] md:text-xs"
                        >
                            @foreach ($accessibleCompanies as $co)
                                @php
                                    $coTag = $co->isNonGstBook()
                                        ? tally_t('tally_sync::app.books.non-gst-short')
                                        : tally_t('tally_sync::app.books.gst-short');
                                    $coPortSuffix = $co->sourcePort() ? ' :'.$co->sourcePort() : '';
                                @endphp
                                <option
                                    value="{{ $co->id }}"
                                    @selected($activeCompany && (int) $activeCompany->id === (int) $co->id)
                                >
                                    {{ $co->name }} [{{ $coTag }}{{ $coPortSuffix }}]{{ $co->is_sandbox ? ' [SANDBOX]' : '' }}
                                </option>
                            @endforeach
                        </select>
                    </form>
                @endif
            @endif

            <div
                class="inline-flex items-center rounded-lg border border-gray-300 bg-white p-0.5 dark:border-gray-700 dark:bg-gray-900"
                role="group"
                aria-label="Language Switcher"
            >
                @foreach (['en' => 'tally_sync::app.locales.en', 'hi_Latn' => 'tally_sync::app.locales.hi_Latn', 'hi_IN' => 'tally_sync::app.locales.hi_IN'] as $code => $langKey)
                    <form
                        method="POST"
                        action="{{ route('admin.tally_sync.preferences.locale') }}"
                        class="inline"
                    >
                        @csrf
                        <input
                            type="hidden"
                            name="ui_locale"
                            value="{{ $code }}"
                        />
                        <button
                            type="submit"
                            class="min-h-[44px] cursor-pointer rounded-md px-3 text-xs font-bold transition-colors md:min-h-[32px] {{ $uiLocale === $code ? 'bg-blue-600 text-white' : 'text-gray-700 hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-gray-800' }}"
                        >
                            @tallyLang($langKey)
                        </button>
                    </form>
                @endforeach
            </div>
        </div>
    </div>

    @php
        $navTabs = [
            ['key' => 'dashboard', 'perm' => 'tally_sync.dashboard', 'route' => 'admin.tally_sync.dashboard.index', 'label' => 'tally_sync::app.menu.dashboard'],
            ['key' => 'vouchers', 'perm' => 'tally_sync.vouchers', 'route' => 'admin.tally_sync.vouchers.index', 'label' => 'tally_sync::app.menu.vouchers'],
            ['key' => 'reports', 'perm' => 'tally_sync.reports', 'route' => 'admin.tally_sync.reports.index', 'label' => 'tally_sync::app.menu.reports'],
            ['key' => 'stock', 'perm' => 'tally_sync.stock', 'route' => 'admin.tally_sync.stock.index', 'label' => 'tally_sync::app.menu.stock'],
            ['key' => 'parties', 'perm' => 'tally_sync.parties', 'route' => 'admin.tally_sync.parties.index', 'label' => 'tally_sync::app.menu.parties'],
            ['key' => 'backups', 'perm' => 'tally_sync.backups', 'route' => 'admin.tally_sync.backups.index', 'label' => 'tally_sync::app.menu.backups'],
            ['key' => 'setup', 'perm' => 'tally_sync.setup', 'route' => 'admin.tally_sync.setup.index', 'label' => 'tally_sync::app.menu.setup'],
            ['key' => 'team', 'perm' => 'tally_sync.team_access', 'route' => 'admin.tally_sync.team_access.index', 'label' => 'tally_sync::app.menu.team-access'],
        ];
    @endphp

    <nav class="flex max-w-full items-center gap-1.5 overflow-x-auto border-b border-gray-200 pb-2 dark:border-gray-800">
        @foreach ($navTabs as $tabItem)
            @if (bouncer()->hasPermission($tabItem['perm']))
                <a
                    href="{{ route($tabItem['route']) }}"
                    class="inline-flex min-h-[44px] shrink-0 items-center rounded-lg px-3.5 text-xs font-semibold transition-colors md:min-h-[36px] {{ ($activeHub ?? '') === $tabItem['key'] ? 'bg-blue-600 text-white shadow-xs' : 'bg-white text-gray-700 hover:bg-gray-100 dark:bg-gray-900 dark:text-gray-200 dark:hover:bg-gray-800' }}"
                >
                    @tallyLang($tabItem['label'])
                </a>
            @endif
        @endforeach
    </nav>
</div>
