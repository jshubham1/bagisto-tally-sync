<div class="box-shadow rounded-xl bg-white p-8 text-center dark:bg-gray-900">
    <h2 class="text-lg font-bold text-gray-900 dark:text-white">
        @tallyLang('tally_sync::app.common.no-company-title')
    </h2>
    <p class="mx-auto mt-2 max-w-xl text-xs text-gray-600 dark:text-gray-300">
        @tallyLang('tally_sync::app.common.no-company-body')
    </p>
    <div class="mt-5">
        <a
            href="{{ route('admin.tally_sync.setup.index') }}"
            class="primary-button inline-flex min-h-[44px] items-center justify-center text-xs!"
        >
            @tallyLang('tally_sync::app.common.go-to-setup')
        </a>
    </div>
</div>
