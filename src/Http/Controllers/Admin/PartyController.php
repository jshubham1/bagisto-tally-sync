<?php

namespace OpenTally\BagistoTallySync\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\View as ViewFacade;
use Illuminate\View\View;
use OpenTally\BagistoTallySync\DataGrids\LedgerDataGrid;
use OpenTally\BagistoTallySync\Http\Middleware\CheckCompanyPermission;
use OpenTally\BagistoTallySync\Http\Requests\StorePartyNoteRequest;
use OpenTally\BagistoTallySync\Models\TallyLedger;
use OpenTally\BagistoTallySync\Repositories\TallyAdminPreferenceRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCommunicationLogRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyUserAccessRepository;
use OpenTally\BagistoTallySync\Repositories\TallyLedgerRepository;
use OpenTally\BagistoTallySync\Repositories\TallyPartyNoteRepository;
use OpenTally\BagistoTallySync\Services\AnalyticsService;
use OpenTally\BagistoTallySync\Services\PdfRendererService;
use OpenTally\BagistoTallySync\Support\TallyLocale;

class PartyController extends TallyAdminController
{
    /**
     * Create a new controller instance.
     */
    public function __construct(
        protected TallyCompanyRepository $companyRepository,
        protected TallyCompanyUserAccessRepository $accessRepository,
        protected TallyAdminPreferenceRepository $preferenceRepository,
        protected TallyLedgerRepository $ledgerRepository,
        protected TallyPartyNoteRepository $partyNoteRepository,
        protected TallyCommunicationLogRepository $communicationLogRepository,
        protected AnalyticsService $analyticsService,
        protected PdfRendererService $pdfRendererService,
    ) {}

    /**
     * Display the Parties hub or serve LedgerDataGrid AJAX rows.
     */
    public function index(Request $request): View|JsonResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        if ($request->ajax()) {
            return datagrid(LedgerDataGrid::class)->process();
        }

        $accessible = $this->accessibleCompanies($this->companyRepository, $this->accessRepository);

        $chrome = $this->buildChromeContext($request, $company, $accessible, 'parties');

        return view('tally_sync::admin.parties.index', array_merge($chrome, [
            'primaryGroup' => (string) $request->input('primary_group', ''),
            'favouritesOnly' => $request->boolean('favourites_only'),
        ]));
    }

    /**
     * Display a Per-Party 360-degree profile with sales trend, ageing, running statement, and notes.
     */
    public function show(Request $request, int $ledgerId): View|JsonResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        $ledger = $this->findAuthorizedLedger($request, $company?->id ?? 0, $ledgerId);

        $period = $this->analyticsService->resolveIndianFyRange(
            $request->input('fy'),
            $request->input('from'),
            $request->input('to'),
            null,
            $request->input('period_mode')
        );

        $profile = $this->analyticsService->partyProfile360(
            (int) $company->id,
            $ledger->tally_guid,
            $period['from'],
            $period['to']
        );

        $statement = $this->analyticsService->buildLedgerStatementData(
            $company,
            $ledger,
            $period['from'],
            $period['to'],
            $request->input('mode') === 'detailed' ? 'detailed' : 'summary'
        );

        $communicationLogs = $this->communicationLogRepository->getModel()
            ->newQuery()
            ->where('tally_company_id', $company->id)
            ->where('ledger_guid', $ledger->tally_guid)
            ->orderByDesc('id')
            ->limit(30)
            ->get();

        $publicStatementUrl = $this->pdfRendererService->signedPublicPdfUrl(
            'statement',
            (int) $ledger->id,
            (int) $company->id,
            [
                'from' => $period['from'],
                'to' => $period['to'],
                'locale' => TallyLocale::code(),
            ]
        );

        if ($request->expectsJson()) {
            return response()->json([
                'period' => $period,
                'profile' => $profile,
                'statement' => $statement,
                'communication_logs' => $communicationLogs,
                'public_statement_url' => $publicStatementUrl,
            ]);
        }

        $accessible = $this->accessibleCompanies($this->companyRepository, $this->accessRepository);

        $chrome = $this->buildChromeContext($request, $company, $accessible, 'parties');

        return view('tally_sync::admin.parties.view', array_merge($chrome, [
            'ledger' => $ledger,
            'period' => $period,
            'profile' => $profile,
            'statement' => $statement,
            'communicationLogs' => $communicationLogs,
            'publicStatementUrl' => $publicStatementUrl,
            'quickReplies' => [
                tally_t('tally_sync::app.parties.quick-promised'),
                tally_t('tally_sync::app.parties.quick-called'),
                tally_t('tally_sync::app.parties.quick-sent-ledger'),
                tally_t('tally_sync::app.parties.quick-dispute'),
            ],
        ]));
    }

    /**
     * Download or return a Summary/Detailed Party Ledger Statement with running Dr/Cr balances.
     */
    public function statement(Request $request, int $ledgerId): Response|JsonResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        $ledger = $this->findAuthorizedLedger($request, $company?->id ?? 0, $ledgerId);

        $period = $this->analyticsService->resolveIndianFyRange(
            $request->input('fy'),
            $request->input('from'),
            $request->input('to'),
            null,
            $request->input('period_mode')
        );

        $mode = $request->input('mode') === 'detailed' ? 'detailed' : 'summary';

        $locale = TallyLocale::normalize((string) $request->input('locale', TallyLocale::code()));

        $statementData = $this->analyticsService->buildLedgerStatementData(
            $company,
            $ledger,
            $period['from'],
            $period['to'],
            $mode
        );

        $format = strtolower(trim((string) $request->input('format', 'pdf')));

        if (
            $request->expectsJson()
            || $format === 'json'
        ) {
            return response()->json([
                'ledger' => $ledger,
                'period' => $period,
                'statement' => $statementData,
            ]);
        }

        if ($format === 'html') {
            $html = ViewFacade::make('tally_sync::pdf.ledger-statement', [
                'company' => $company,
                'ledger' => $ledger,
                'statement' => $statementData,
                'locale' => $locale,
            ])->render();

            return response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
        }

        $pdfBytes = $this->pdfRendererService->renderLedgerStatementPdf($company, $ledger, $statementData, $locale);

        $safeName = preg_replace('/[^a-zA-Z0-9_-]/', '-', $ledger->name) ?: 'party';

        return response($pdfBytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="statement-'.$safeName.'.pdf"',
        ]);
    }

    /**
     * Store a new follow-up note or quick-reply timeline event for a party ledger.
     */
    public function storeNote(StorePartyNoteRequest $request, int $ledgerId): JsonResponse|RedirectResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        $ledger = $this->findAuthorizedLedger($request, $company?->id ?? 0, $ledgerId);

        $validated = $request->validated();

        $note = $this->partyNoteRepository->create([
            'tally_company_id' => (int) $company->id,
            'ledger_guid' => $ledger->tally_guid,
            'admin_id' => (int) auth()->guard('admin')->id(),
            'note_type' => $validated['note_type'] ?? 'manual',
            'body' => (string) $validated['body'],
            'next_followup_date' => $validated['next_followup_date'] ?? null,
        ]);

        $message = tally_t('tally_sync::app.parties.note-saved');

        if ($request->expectsJson()) {
            return response()->json([
                'note' => $note,
                'message' => $message,
            ], 201);
        }

        return back()->with('success', $message);
    }

    /**
     * Toggle the favourite star status on a party ledger.
     */
    public function toggleFavourite(Request $request, int $ledgerId): JsonResponse|RedirectResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        $ledger = $this->findAuthorizedLedger($request, $company?->id ?? 0, $ledgerId);

        $updated = $this->ledgerRepository->update([
            'is_favourite' => ! (bool) $ledger->is_favourite,
        ], (int) $ledger->id);

        $message = tally_t('tally_sync::app.parties.favourite-toggled');

        if ($request->expectsJson()) {
            return response()->json([
                'ledger_id' => (int) $updated->id,
                'is_favourite' => (bool) $updated->is_favourite,
                'message' => $message,
            ]);
        }

        return back()->with('success', $message);
    }

    /**
     * Find a company ledger and enforce allowed_ledger_groups_json RBAC scoping.
     */
    protected function findAuthorizedLedger(Request $request, int $companyId, int $ledgerId): TallyLedger
    {
        $ledger = $this->ledgerRepository->getModel()
            ->newQuery()
            ->where('tally_company_id', $companyId)
            ->where('id', $ledgerId)
            ->first();

        if (! $ledger instanceof TallyLedger) {
            abort(404, 'Tally party ledger not found.');
        }

        $access = CheckCompanyPermission::resolveActiveAccess($request);

        $allowedGroups = CheckCompanyPermission::allowedLedgerGroups($access);

        if (! CheckCompanyPermission::matchesAllowedGroup($allowedGroups, [$ledger->parent_group, $ledger->primary_group])) {
            abort(403, 'You do not have access to this ledger group.');
        }

        return $ledger;
    }
}
