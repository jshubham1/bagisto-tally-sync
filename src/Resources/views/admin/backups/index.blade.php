<x-admin::layouts>
    <x-slot:title>
        @tallyLang('tally_sync::app.backups.title')
    </x-slot>

    @include('tally_sync::admin.partials.header', [
        'pageTitle' => tally_t('tally_sync::app.backups.title'),
        'pageSubtitle' => tally_t('tally_sync::app.backups.subtitle'),
    ])

    @if (! $activeCompany)
        @include('tally_sync::admin.partials.empty-company')
    @else
        <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
            <div class="flex flex-wrap items-center gap-2">
                @if ($canManageBackups && bouncer()->hasPermission('tally_sync.backups.manage'))
                    <form method="POST" action="{{ route('admin.tally_sync.backups.trigger') }}">
                        @csrf
                        <input type="hidden" name="company_id" value="{{ $activeCompany->id }}" />
                        <button type="submit" class="primary-button min-h-[44px] text-xs! md:min-h-[38px]">
                            @tallyLang('tally_sync::app.backups.take-now')
                        </button>
                    </form>
                @endif
                <a href="{{ route('admin.tally_sync.backups.recovery_card') }}" target="_blank" class="secondary-button inline-flex min-h-[44px] items-center text-xs! md:min-h-[38px]">
                    @tallyLang('tally_sync::app.backups.recovery-card')
                </a>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                @if (bouncer()->hasPermission('tally_sync.audit_logs'))
                    <a href="{{ route('admin.tally_sync.audit_logs.index') }}" class="secondary-button inline-flex min-h-[44px] items-center text-xs! md:min-h-[38px]">
                        @tallyLang('tally_sync::app.backups.audit-logs-tab')
                    </a>
                @endif
                @if (bouncer()->hasPermission('tally_sync.team_access'))
                    <a href="{{ route('admin.tally_sync.team_access.index') }}" class="secondary-button inline-flex min-h-[44px] items-center text-xs! md:min-h-[38px]">
                        @tallyLang('tally_sync::app.backups.team-access-tab')
                    </a>
                @endif
            </div>
        </div>

        @if ($canManageBackups && bouncer()->hasPermission('tally_sync.backups.manage'))
            <form
                method="POST"
                action="{{ route('admin.tally_sync.backups.policy') }}"
                class="box-shadow mb-4 grid grid-cols-1 gap-3 rounded-xl bg-white p-4 text-xs dark:bg-gray-900 sm:grid-cols-2 lg:grid-cols-4"
            >
                @csrf
                <input type="hidden" name="company_id" value="{{ $activeCompany->id }}" />

                <div class="min-w-0">
                    <label class="mb-1 block text-[11px] font-bold uppercase text-gray-500">
                        @tallyLang('tally_sync::app.backups.schedule-cadence')
                    </label>
                    <select
                        name="cadence"
                        class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 text-base font-semibold dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                    >
                        <option value="daily" @selected(($backupPolicy['cadence'] ?? $backupPolicy['schedule'] ?? 'daily') === 'daily')>Daily</option>
                        <option value="weekly" @selected(($backupPolicy['cadence'] ?? $backupPolicy['schedule'] ?? '') === 'weekly')>Weekly</option>
                        <option value="monthly" @selected(($backupPolicy['cadence'] ?? $backupPolicy['schedule'] ?? '') === 'monthly')>Monthly</option>
                        <option value="manual" @selected(($backupPolicy['cadence'] ?? $backupPolicy['schedule'] ?? '') === 'manual')>Manual Only</option>
                    </select>
                </div>

                <div class="min-w-0">
                    <label class="mb-1 block text-[11px] font-bold uppercase text-gray-500">
                        @tallyLang('tally_sync::app.backups.schedule-time')
                    </label>
                    <input
                        type="text"
                        name="time_ist"
                        value="{{ $backupPolicy['time_ist'] ?? '02:00' }}"
                        placeholder="02:00"
                        class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-3 font-mono text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                    />
                </div>

                <div class="flex items-end">
                    <label class="inline-flex min-h-[44px] cursor-pointer items-center gap-2 font-semibold md:min-h-[38px]">
                        <input type="hidden" name="enabled" value="0" />
                        <input type="checkbox" name="enabled" value="1" class="h-5 w-5 rounded border-gray-300" @checked((bool) ($backupPolicy['enabled'] ?? true)) />
                        <span>@tallyLang('tally_sync::app.backups.schedule-title')</span>
                    </label>
                </div>

                <div class="flex items-end">
                    <button type="submit" class="primary-button min-h-[44px] w-full text-xs! md:min-h-[38px]">
                        @tallyLang('tally_sync::app.common.save')
                    </button>
                </div>
            </form>
        @endif

        @if ($latestCaShare)
            <div class="mb-4 rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-xs dark:border-emerald-900 dark:bg-emerald-950/40">
                <div class="font-bold text-emerald-900 dark:text-emerald-200">
                    CA Expiring Download Link (Encrypted .otbak · Key Fingerprint: {{ $latestCaShare['key_fingerprint'] }})
                </div>
                <input
                    type="text"
                    readonly
                    value="{{ $latestCaShare['download_url'] }}"
                    class="mt-2 min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-emerald-300 bg-white px-3 font-mono text-base dark:border-emerald-800 dark:bg-gray-950 md:min-h-[38px] md:text-xs"
                />
            </div>
        @endif

        <div class="mb-5 space-y-3">
            @foreach ($snapshots as $snap)
                <div class="box-shadow rounded-xl bg-white p-4 text-xs dark:bg-gray-900">
                    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                        <div class="w-full min-w-0 sm:w-auto sm:flex-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="font-mono font-bold">{{ substr((string) $snap->backup_uuid, 0, 12) }}</span>
                                <span class="{{ $snap->status === 'verified' ? 'label-active' : 'label-pending' }}">
                                    {{ $snap->status === 'verified' ? tally_t('tally_sync::app.backups.verified-badge') : strtoupper((string) $snap->status) }}
                                </span>
                                <span class="rounded bg-gray-100 px-2 py-0.5 font-semibold uppercase dark:bg-gray-800">{{ $snap->retention_tier }}</span>
                                @if ($snap->is_pinned)
                                    <span class="rounded bg-amber-100 px-2 py-0.5 font-bold text-amber-900">{{ $snap->pin_label ?: 'PINNED' }}</span>
                                @endif
                            </div>
                            <div class="mt-1 text-[11px] text-gray-500">
                                Folder {{ $snap->company_folder_number }} &middot; {{ $snap->snapshot_method }} &middot; SHA-256: <span class="font-mono">{{ substr((string) ($snap->ciphertext_sha256 ?? ''), 0, 16) }}</span>
                            </div>
                        </div>

                        @if ($snap->status === 'verified')
                            <div class="flex flex-wrap items-center gap-2">
                                <a href="{{ route('admin.tally_sync.backups.download', $snap->backup_uuid) }}" class="secondary-button inline-flex min-h-[44px] items-center text-xs! md:min-h-[36px]">
                                    @tallyLang('tally_sync::app.common.download')
                                </a>
                                <a
                                    href="http://127.0.0.1:19450/restore?backup_uuid={{ urlencode((string) $snap->backup_uuid) }}"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="primary-button inline-flex min-h-[44px] items-center text-xs! md:min-h-[36px]"
                                >
                                    @tallyLang('tally_sync::app.backups.restore-safe')
                                </a>
                            </div>
                        @endif
                    </div>

                    @if ($canManageBackups && $snap->status === 'verified' && bouncer()->hasPermission('tally_sync.backups.manage'))
                        <div class="mt-3 flex flex-wrap items-center gap-3 border-t border-gray-100 pt-3 dark:border-gray-800">
                            <form method="POST" action="{{ route('admin.tally_sync.backups.pin', $snap->backup_uuid) }}" class="flex w-full flex-wrap items-center gap-2 sm:w-auto">
                                @csrf
                                <input type="hidden" name="is_pinned" value="{{ $snap->is_pinned ? 0 : 1 }}" />
                                <input
                                    type="text"
                                    name="pin_label"
                                    value="{{ $snap->pin_label }}"
                                    placeholder="FY Close / Audit Label"
                                    class="min-h-[44px] w-full min-w-0 flex-1 rounded-lg border border-gray-300 bg-white px-2.5 text-base sm:w-auto dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[36px] md:text-xs"
                                />
                                <button type="submit" class="secondary-button min-h-[44px] w-full text-xs! sm:w-auto md:min-h-[36px]">
                                    {{ $snap->is_pinned ? 'Unpin' : 'Pin' }}
                                </button>
                            </form>

                            <form method="POST" action="{{ route('admin.tally_sync.backups.share', $snap->backup_uuid) }}" class="flex w-full flex-wrap items-center gap-2 sm:w-auto">
                                @csrf
                                <input
                                    type="email"
                                    name="recipient_email"
                                    required
                                    placeholder="ca@firm.in"
                                    class="min-h-[44px] w-full min-w-0 flex-1 rounded-lg border border-gray-300 bg-white px-2.5 text-base sm:w-auto dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[36px] md:text-xs"
                                />
                                <select
                                    name="ttl_hours"
                                    class="min-h-[44px] w-full min-w-0 rounded-lg border border-gray-300 bg-white px-2.5 text-base sm:w-auto dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[36px] md:text-xs"
                                >
                                    <option value="5">5h</option>
                                    <option value="12">12h</option>
                                    <option value="24" selected>24h</option>
                                </select>
                                <button type="submit" class="secondary-button min-h-[44px] w-full text-xs! sm:w-auto md:min-h-[36px]">
                                    @tallyLang('tally_sync::app.backups.share-ca')
                                </button>
                            </form>
                        </div>
                    @endif
                </div>
            @endforeach
        </div>

        <div class="box-shadow rounded-xl bg-white p-4 dark:bg-gray-900">
            <x-admin::datagrid :src="route('admin.tally_sync.backups.index')" />
        </div>
    @endif
</x-admin::layouts>
