<x-admin::layouts>
    <x-slot:title>
        @tallyLang('tally_sync::app.audit.title')
    </x-slot>

    @include('tally_sync::admin.partials.header', [
        'pageTitle' => tally_t('tally_sync::app.audit.title'),
        'pageSubtitle' => tally_t('tally_sync::app.audit.subtitle'),
    ])

    @if (! $activeCompany)
        @include('tally_sync::admin.partials.empty-company')
    @else
        @if ($isSuperAdmin && $recentLogs->isNotEmpty())
            <div class="box-shadow mb-5 rounded-xl bg-white p-4 dark:bg-gray-900">
                <h2 class="mb-3 text-sm font-bold text-gray-900 dark:text-white">
                    Recent Write Audits (@tallyLang('tally_sync::app.common.super-admin-only') Raw XML Inspector)
                </h2>
                <div class="max-w-full overflow-x-auto">
                    <table class="w-full border-collapse text-left text-xs">
                        <thead>
                            <tr class="border-b border-gray-200 text-gray-500 dark:border-gray-800">
                                <th class="py-2 pr-3">Action</th>
                                <th class="py-2 pr-3">Mode</th>
                                <th class="py-2 pr-3">Remote ID</th>
                                <th class="py-2 pr-3">Verdict</th>
                                <th class="py-2 text-right">Encrypted XML</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                            @foreach ($recentLogs as $log)
                                <tr>
                                    <td class="py-2 pr-3 font-semibold">{{ $log->action_type }}</td>
                                    <td class="py-2 pr-3">{{ $log->posting_mode }}</td>
                                    <td class="py-2 pr-3 font-mono">{{ $log->remote_id }}</td>
                                    <td class="py-2 pr-3">{{ strtoupper((string) $log->readback_verdict) }}</td>
                                    <td class="py-2 text-right">
                                        <a
                                            href="{{ route('admin.tally_sync.audit_logs.xml', $log->id) }}"
                                            target="_blank"
                                            class="secondary-button inline-flex min-h-[44px] items-center text-xs! md:min-h-[36px]"
                                        >
                                            @tallyLang('tally_sync::app.audit.decrypt-xml')
                                        </a>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        <div class="box-shadow rounded-xl bg-white p-4 dark:bg-gray-900">
            <x-admin::datagrid :src="route('admin.tally_sync.audit_logs.index')" />
        </div>
    @endif
</x-admin::layouts>
