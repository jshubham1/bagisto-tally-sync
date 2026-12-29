<?php

namespace OpenTally\BagistoTallySync\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use OpenTally\BagistoTallySync\Http\Middleware\CheckCompanyPermission;
use OpenTally\BagistoTallySync\Http\Requests\SendReminderRequest;
use OpenTally\BagistoTallySync\Http\Requests\StoreReminderRuleRequest;
use OpenTally\BagistoTallySync\Models\TallyReminderRule;
use OpenTally\BagistoTallySync\Repositories\TallyAdminPreferenceRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCommunicationLogRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyUserAccessRepository;
use OpenTally\BagistoTallySync\Repositories\TallyLedgerRepository;
use OpenTally\BagistoTallySync\Repositories\TallyReminderRuleRepository;
use OpenTally\BagistoTallySync\Services\ReminderService;
use OpenTally\BagistoTallySync\Support\PaiseFormatter;
use OpenTally\BagistoTallySync\Support\TallyLocale;

class ReminderController extends TallyAdminController
{
    /**
     * Create a new controller instance.
     */
    public function __construct(
        protected TallyCompanyRepository $companyRepository,
        protected TallyCompanyUserAccessRepository $accessRepository,
        protected TallyAdminPreferenceRepository $preferenceRepository,
        protected TallyReminderRuleRepository $reminderRuleRepository,
        protected TallyCommunicationLogRepository $communicationLogRepository,
        protected TallyLedgerRepository $ledgerRepository,
        protected ReminderService $reminderService,
    ) {}

    /**
     * Display Cloud Auto-Reminder Rules CRUD, instant/bulk reminder composer, and delivery history.
     */
    public function index(Request $request): View
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        $accessible = $this->accessibleCompanies($this->companyRepository, $this->accessRepository);

        $chrome = $this->buildChromeContext($request, $company, $accessible, 'parties');

        $access = CheckCompanyPermission::resolveActiveAccess($request);

        $allowedLedgerGroups = CheckCompanyPermission::allowedLedgerGroups($access);

        $rules = $company
            ? $this->reminderRuleRepository->getModel()->newQuery()
                ->where('tally_company_id', $company->id)
                ->orderByDesc('id')
                ->get()
            : collect();

        $logs = $company
            ? $this->communicationLogRepository->getModel()->newQuery()
                ->where('tally_company_id', $company->id)
                ->orderByDesc('id')
                ->limit(50)
                ->get()
            : collect();

        $debtors = $company
            ? $this->ledgerRepository->getModel()->newQuery()
                ->where('tally_company_id', $company->id)
                ->where('primary_group', 'sundry_debtors')
                ->where('closing_balance', '<', 0)
                ->whereNull('deleted_in_tally_at')
                ->orderBy('closing_balance')
                ->limit(150)
                ->get(['id', 'tally_guid', 'name', 'parent_group', 'primary_group', 'mobile', 'email', 'closing_balance'])
                ->filter(static fn ($ledger): bool => CheckCompanyPermission::matchesAllowedGroup(
                    $allowedLedgerGroups,
                    [$ledger->parent_group, $ledger->primary_group]
                ))
                ->values()
            : collect();

        return view('tally_sync::admin.reminders.index', array_merge($chrome, [
            'rules' => $rules,
            'logs' => $logs,
            'debtors' => $debtors,
        ]));
    }

    /**
     * Dispatch a 1-tap instant or bulk multi-party payment reminder across WhatsApp or Email.
     */
    public function send(SendReminderRequest $request): JsonResponse|RedirectResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        if (! $company) {
            abort(422, 'No active Tally company selected.');
        }

        $validated = $request->validated();

        $targetGuids = isset($validated['ledger_guids']) && is_array($validated['ledger_guids'])
            ? $validated['ledger_guids']
            : [(string) $validated['ledger_guid']];

        $this->assertAllowedLedgerGuids($request, (int) $company->id, $targetGuids);

        $channel = (string) ($validated['channel'] ?? 'whatsapp_wa_me');

        $locale = TallyLocale::normalize((string) ($validated['locale'] ?? TallyLocale::HINGLISH));

        $adminId = (int) auth()->guard('admin')->id();

        if (
            isset($validated['ledger_guids'])
            && is_array($validated['ledger_guids'])
        ) {
            $results = $this->reminderService->sendBulkReminders(
                $company,
                $validated['ledger_guids'],
                $channel,
                $locale,
                $adminId
            );
        } else {
            $results = [
                $this->reminderService->sendInstantReminder(
                    $company,
                    (string) $validated['ledger_guid'],
                    $channel,
                    $locale,
                    $adminId,
                    $validated['bill_name'] ?? null
                ),
            ];
        }

        $firstWaMeUrl = null;

        foreach ($results as $result) {
            if (
                is_string($result['wa_me_url'] ?? null)
                && $result['wa_me_url'] !== ''
            ) {
                $firstWaMeUrl = $result['wa_me_url'];

                break;
            }
        }

        $message = tally_t('tally_sync::app.ageing.reminder-sent', ['count' => count($results)]);

        if ($request->expectsJson()) {
            return response()->json([
                'count' => count($results),
                'wa_me_url' => $firstWaMeUrl,
                'results' => $results,
                'message' => $message,
            ]);
        }

        return back()
            ->with('success', $message)
            ->with('tally_wa_me_url', $firstWaMeUrl)
            ->with('tally_reminder_results', $results);
    }

    /**
     * Create a new cloud-scheduled auto-reminder rule.
     */
    public function storeRule(StoreReminderRuleRequest $request): JsonResponse|RedirectResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        if (! $company) {
            abort(422, 'No active Tally company selected.');
        }

        $validated = $request->validated();

        $minOverdue = PaiseFormatter::toDecimal(
            PaiseFormatter::fromDecimal((string) ($validated['min_overdue_amount'] ?? '0'))
        );

        $rule = $this->reminderRuleRepository->create([
            'tally_company_id' => (int) $company->id,
            'name' => (string) $validated['name'],
            'scope_type' => (string) $validated['scope_type'],
            'scope_value' => $validated['scope_value'] ?? null,
            'channel' => (string) $validated['channel'],
            'cadence' => (string) $validated['cadence'],
            'offset_days' => (int) ($validated['offset_days'] ?? 0),
            'send_time_ist' => (string) ($validated['send_time_ist'] ?? '10:00'),
            'min_overdue_amount' => $minOverdue,
            'template_locale' => TallyLocale::normalize((string) ($validated['template_locale'] ?? TallyLocale::HINGLISH)),
            'auto_stop_on_paid' => (bool) ($validated['auto_stop_on_paid'] ?? true),
            'is_enabled' => (bool) ($validated['is_enabled'] ?? false),
            'created_by_admin_id' => (int) auth()->guard('admin')->id(),
        ]);

        $message = tally_t('tally_sync::app.ageing.rule-created');

        if ($request->expectsJson()) {
            return response()->json(['rule' => $rule, 'message' => $message], 201);
        }

        return back()->with('success', $message);
    }

    /**
     * Update an existing cloud auto-reminder rule scoped to the active company.
     */
    public function update(StoreReminderRuleRequest $request, int $ruleId): JsonResponse|RedirectResponse
    {
        return $this->updateRule($request, $ruleId);
    }

    /**
     * Update an existing cloud auto-reminder rule scoped to the active company.
     */
    public function updateRule(StoreReminderRuleRequest $request, int $ruleId): JsonResponse|RedirectResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        $rule = $this->findCompanyRule($company?->id ?? 0, $ruleId);

        $validated = $request->validated();

        $minOverdue = PaiseFormatter::toDecimal(
            PaiseFormatter::fromDecimal((string) ($validated['min_overdue_amount'] ?? '0'))
        );

        $updated = $this->reminderRuleRepository->update([
            'name' => (string) $validated['name'],
            'scope_type' => (string) $validated['scope_type'],
            'scope_value' => $validated['scope_value'] ?? null,
            'channel' => (string) $validated['channel'],
            'cadence' => (string) $validated['cadence'],
            'offset_days' => (int) ($validated['offset_days'] ?? 0),
            'send_time_ist' => (string) ($validated['send_time_ist'] ?? '10:00'),
            'min_overdue_amount' => $minOverdue,
            'template_locale' => TallyLocale::normalize((string) ($validated['template_locale'] ?? TallyLocale::HINGLISH)),
            'auto_stop_on_paid' => (bool) ($validated['auto_stop_on_paid'] ?? true),
            'is_enabled' => (bool) ($validated['is_enabled'] ?? false),
        ], (int) $rule->id);

        $message = tally_t('tally_sync::app.ageing.rule-updated');

        if ($request->expectsJson()) {
            return response()->json(['rule' => $updated, 'message' => $message]);
        }

        return back()->with('success', $message);
    }

    /**
     * Toggle the enabled/disabled state of a cloud auto-reminder rule in one click.
     */
    public function toggle(Request $request, int $ruleId): JsonResponse|RedirectResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        $rule = $this->findCompanyRule($company?->id ?? 0, $ruleId);

        $nextEnabled = $request->has('is_enabled')
            ? $request->boolean('is_enabled')
            : ! (bool) $rule->is_enabled;

        $updated = $this->reminderRuleRepository->update([
            'is_enabled' => $nextEnabled,
        ], (int) $rule->id);

        $message = tally_t('tally_sync::app.ageing.rule-updated');

        if ($request->expectsJson()) {
            return response()->json([
                'rule' => $updated,
                'is_enabled' => (bool) $updated->is_enabled,
                'message' => $message,
            ]);
        }

        return back()->with('success', $message);
    }

    /**
     * Delete a cloud auto-reminder rule scoped to the active company.
     */
    public function destroyRule(Request $request, int $ruleId): JsonResponse|RedirectResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        $rule = $this->findCompanyRule($company?->id ?? 0, $ruleId);

        $this->reminderRuleRepository->delete((int) $rule->id);

        $message = tally_t('tally_sync::app.ageing.rule-deleted');

        if ($request->expectsJson()) {
            return response()->json(['deleted' => true, 'message' => $message]);
        }

        return back()->with('success', $message);
    }

    /**
     * Enforce allowed_ledger_groups_json RBAC scoping across all reminder target ledgers.
     *
     * @param  array<int, string>  $ledgerGuids
     */
    protected function assertAllowedLedgerGuids(Request $request, int $companyId, array $ledgerGuids): void
    {
        $access = CheckCompanyPermission::resolveActiveAccess($request);

        $allowedGroups = CheckCompanyPermission::allowedLedgerGroups($access);

        if ($allowedGroups === null) {
            return;
        }

        $ledgers = $this->ledgerRepository->getModel()
            ->newQuery()
            ->where('tally_company_id', $companyId)
            ->whereIn('tally_guid', $ledgerGuids)
            ->get(['tally_guid', 'parent_group', 'primary_group']);

        foreach ($ledgers as $ledger) {
            if (! CheckCompanyPermission::matchesAllowedGroup($allowedGroups, [$ledger->parent_group, $ledger->primary_group])) {
                abort(403, 'You do not have access to send reminders for this ledger group.');
            }
        }
    }

    /**
     * Find a reminder rule scoped strictly to the active company or abort 404.
     */
    protected function findCompanyRule(int $companyId, int $ruleId): TallyReminderRule
    {
        $rule = $this->reminderRuleRepository->getModel()
            ->newQuery()
            ->where('tally_company_id', $companyId)
            ->where('id', $ruleId)
            ->first();

        if (! $rule instanceof TallyReminderRule) {
            abort(404, 'Reminder rule not found.');
        }

        return $rule;
    }
}
