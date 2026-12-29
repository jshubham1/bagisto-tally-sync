<x-admin::layouts>
    <x-slot:title>
        @tallyLang('tally_sync::app.team.title')
    </x-slot>

    @include('tally_sync::admin.partials.header', [
        'pageTitle' => tally_t('tally_sync::app.team.title'),
        'pageSubtitle' => tally_t('tally_sync::app.team.subtitle'),
    ])

    @if (! $activeCompany)
        @include('tally_sync::admin.partials.empty-company')
    @else
        <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
            <form
                method="POST"
                action="{{ route('admin.tally_sync.team_access.update') }}"
                class="box-shadow min-w-0 rounded-xl bg-white p-4 dark:bg-gray-900"
            >
                @csrf
                <input type="hidden" name="company_id" value="{{ $activeCompany->id }}" />

                <h2 class="mb-3 text-sm font-bold text-gray-900 dark:text-white">
                    Assign Staff Access ({{ $activeCompany->name }})
                </h2>

                <div class="space-y-3 text-xs">
                    <div class="min-w-0">
                        <label class="mb-1 block font-bold">Admin User</label>
                        <select
                            name="admin_id"
                            required
                            class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-2.5 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                        >
                            @foreach ($admins as $adm)
                                <option value="{{ $adm->id }}">{{ $adm->name }} ({{ $adm->email }})</option>
                            @endforeach
                        </select>
                    </div>

                    <div class="min-w-0">
                        <label class="mb-1 block font-bold">Role Preset</label>
                        <select
                            name="role_preset"
                            class="min-h-[44px] w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white px-2.5 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:min-h-[38px] md:text-xs"
                        >
                            <option value="owner">@tallyLang('tally_sync::app.team.preset-owner')</option>
                            <option value="accountant">@tallyLang('tally_sync::app.team.preset-accountant')</option>
                            <option value="sales_staff">@tallyLang('tally_sync::app.team.preset-sales-staff')</option>
                            <option value="viewer">@tallyLang('tally_sync::app.team.preset-viewer')</option>
                            <option value="custom">@tallyLang('tally_sync::app.team.preset-custom')</option>
                        </select>
                    </div>

                    <div class="space-y-1.5 rounded-lg border border-gray-200 p-3 dark:border-gray-800">
                        <div class="font-bold text-gray-600 dark:text-gray-300">Custom Capability Overrides</div>
                        @foreach ([
                            'can_view_pnl' => 'View Profit & Loss',
                            'can_view_balance_sheet' => 'View Balance Sheet',
                            'can_view_trial_balance' => 'View Trial Balance',
                            'can_view_purchase_cost' => 'View Purchase Costs',
                            'can_view_cash_bank' => 'View Cash & Bank',
                            'can_manage_backups' => 'Manage Cloud Backups',
                            'can_approve_vouchers' => 'Approve Pending Vouchers',
                        ] as $flag => $label)
                            <label class="flex min-h-[44px] cursor-pointer items-center gap-2.5 md:min-h-[30px]">
                                <input type="hidden" name="{{ $flag }}" value="0" />
                                <input type="checkbox" name="{{ $flag }}" value="1" class="h-5 w-5 rounded border-gray-300" />
                                <span>{{ $label }}</span>
                            </label>
                        @endforeach
                    </div>

                    @if (! empty($ledgerGroups))
                        <div class="min-w-0">
                            <label class="mb-1 block font-bold">Allowed Ledger Groups (Optional Scope)</label>
                            <select
                                name="allowed_ledger_groups_json[]"
                                multiple
                                size="4"
                                class="w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white p-2 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:text-xs"
                            >
                                @foreach ($ledgerGroups as $grp)
                                    <option value="{{ $grp }}">{{ $grp }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endif

                    @if (! empty($stockGroups))
                        <div class="min-w-0">
                            <label class="mb-1 block font-bold">Allowed Stock Groups (Optional Scope)</label>
                            <select
                                name="allowed_stock_groups_json[]"
                                multiple
                                size="4"
                                class="w-full min-w-0 max-w-full rounded-lg border border-gray-300 bg-white p-2 text-base dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 md:text-xs"
                            >
                                @foreach ($stockGroups as $sGrp)
                                    <option value="{{ $sGrp }}">{{ $sGrp }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endif

                    <button type="submit" class="primary-button min-h-[44px] w-full text-xs! md:min-h-[40px]">
                        @tallyLang('tally_sync::app.common.save')
                    </button>
                </div>
            </form>

            <div class="box-shadow min-w-0 rounded-xl bg-white p-4 dark:bg-gray-900 lg:col-span-2">
                <h2 class="mb-3 text-sm font-bold text-gray-900 dark:text-white">
                    Assigned Company Team Members ({{ $assignments->count() }})
                </h2>

                <div class="max-w-full overflow-x-auto">
                    <table class="w-full border-collapse text-left text-xs">
                        <thead>
                            <tr class="border-b border-gray-200 text-gray-500 dark:border-gray-800">
                                <th class="py-2 pr-3">Staff</th>
                                <th class="py-2 pr-3">Preset</th>
                                <th class="py-2 pr-3">Financials &amp; Cost</th>
                                <th class="py-2 pr-3">Backups / Approvals</th>
                                <th class="py-2 text-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                            @forelse ($assignments as $row)
                                <tr>
                                    <td class="py-2.5 pr-3 font-semibold">
                                        {{ $row->admin?->name ?? '#'.$row->admin_id }}
                                        <div class="text-[11px] font-normal text-gray-500">{{ $row->admin?->email }}</div>
                                    </td>
                                    <td class="py-2.5 pr-3">
                                        <span class="label-active uppercase">{{ $row->role_preset }}</span>
                                    </td>
                                    <td class="py-2.5 pr-3 font-mono text-[11px]">
                                        P&amp;L:{{ $row->can_view_pnl ? 'Y' : 'N' }}
                                        BS:{{ $row->can_view_balance_sheet ? 'Y' : 'N' }}
                                        TB:{{ $row->can_view_trial_balance ? 'Y' : 'N' }}
                                        CB:{{ $row->can_view_cash_bank ? 'Y' : 'N' }}
                                        COST:{{ $row->can_view_purchase_cost ? 'Y' : 'N' }}
                                    </td>
                                    <td class="py-2.5 pr-3 font-mono text-[11px]">
                                        BKP:{{ $row->can_manage_backups ? 'Y' : 'N' }}
                                        APV:{{ $row->can_approve_vouchers ? 'Y' : 'N' }}
                                    </td>
                                    <td class="py-2.5 text-right">
                                        <form method="POST" action="{{ route('admin.tally_sync.team_access.destroy', $row->id) }}">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="inline-flex min-h-[44px] cursor-pointer items-center rounded-lg bg-rose-50 px-3 text-xs font-bold text-rose-700 hover:bg-rose-100 md:min-h-[34px]">
                                                @tallyLang('tally_sync::app.common.delete')
                                            </button>
                                        </form>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="py-6 text-center text-gray-400">—</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    @endif
</x-admin::layouts>
