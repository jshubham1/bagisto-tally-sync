<?php

namespace OpenTally\BagistoTallySync\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use OpenTally\BagistoTallySync\DataGrids\LedgerDataGrid;
use OpenTally\BagistoTallySync\Http\Requests\StorePartyNoteRequest;
use OpenTally\BagistoTallySync\Models\TallyLedger;
use OpenTally\BagistoTallySync\Repositories\TallyAdminPreferenceRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyUserAccessRepository;
use OpenTally\BagistoTallySync\Repositories\TallyLedgerRepository;
use OpenTally\BagistoTallySync\Repositories\TallyPartyNoteRepository;
use OpenTally\BagistoTallySync\Services\AnalyticsService;
use OpenTally\BagistoTallySync\Services\PdfRendererService;
use OpenTally\BagistoTallySync\Support\PaiseFormatter;
use OpenTally\BagistoTallySync\Support\SignPresenter;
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
     * Display a Per-Party 360-degree profile with sales trend chart, ageing, vouchers, and follow-up notes.
     */
    public function show(Request $request, int $ledgerId): View|JsonResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        $ledger = $this->findCompanyLedger($company?->id ?? 0, $ledgerId);

        $period = $this->analyticsService->resolveIndianFyRange(
            $request->input('fy'),
            $request->input('from'),
            $request->input('to')
        );

        $profile = $this->analyticsService->partyProfile360(
            (int) $company->id,
            $ledger->tally_guid,
            $period['from'],
            $period['to']
        );

        if ($request->expectsJson()) {
            return response()->json([
                'period' => $period,
                'profile' => $profile,
            ]);
        }

        $accessible = $this->accessibleCompanies($this->companyRepository, $this->accessRepository);

        $chrome = $this->buildChromeContext($request, $company, $accessible, 'parties');

        return view('tally_sync::admin.parties.view', array_merge($chrome, [
            'ledger' => $ledger,
            'period' => $period,
            'profile' => $profile,
            'quickReplies' => [
                tally_t('tally_sync::app.parties.quick-promised'),
                tally_t('tally_sync::app.parties.quick-called'),
                tally_t('tally_sync::app.parties.quick-sent-ledger'),
                tally_t('tally_sync::app.parties.quick-dispute'),
            ],
        ]));
    }

    /**
     * Download a Summary or Detailed Party Ledger Statement PDF in en, hi_Latn, or hi_IN.
     */
    public function statement(Request $request, int $ledgerId): Response
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        $ledger = $this->findCompanyLedger($company?->id ?? 0, $ledgerId);

        $period = $this->analyticsService->resolveIndianFyRange(
            $request->input('fy'),
            $request->input('from'),
            $request->input('to')
        );

        $mode = $request->input('mode') === 'detailed' ? 'detailed' : 'summary';

        $locale = TallyLocale::normalize((string) $request->input('locale', TallyLocale::code()));

        $rows = DB::table('tally_voucher_ledger_entries as tvle')
            ->join('tally_vouchers as tv', 'tv.id', '=', 'tvle.tally_voucher_id')
            ->select([
                'tv.voucher_date',
                'tv.voucher_type',
                'tv.voucher_number',
                'tv.narration',
                'tvle.signed_amount',
            ])
            ->where('tv.tally_company_id', $company->id)
            ->where('tvle.ledger_guid', $ledger->tally_guid)
            ->where('tv.is_cancelled', false)
            ->where('tv.is_optional', false)
            ->whereNull('tv.deleted_in_tally_at')
            ->whereBetween('tv.voucher_date', [$period['from'], $period['to']])
            ->orderBy('tv.voucher_date')
            ->orderBy('tv.id')
            ->get();

        $entries = [];

        foreach ($rows as $row) {
            $paise = PaiseFormatter::fromDecimal((string) $row->signed_amount);

            $entries[] = [
                'voucher_date' => (string) $row->voucher_date,
                'voucher_type' => (string) $row->voucher_type,
                'voucher_number' => (string) ($row->voucher_number ?? ''),
                'narration' => $mode === 'detailed' ? (string) ($row->narration ?? '') : (string) $row->voucher_type,
                'debit' => $paise < 0 ? PaiseFormatter::formatInr(abs($paise)) : '',
                'credit' => $paise > 0 ? PaiseFormatter::formatInr($paise) : '',
            ];
        }

        $statementData = [
            'mode' => $mode,
            'period_from' => $period['from'],
            'period_to' => $period['to'],
            'opening_balance_display' => SignPresenter::presentFromDecimal((string) $ledger->opening_balance),
            'closing_balance_display' => SignPresenter::presentFromDecimal((string) $ledger->closing_balance),
            'entries' => $entries,
        ];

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

        $ledger = $this->findCompanyLedger($company?->id ?? 0, $ledgerId);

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

        $ledger = $this->findCompanyLedger($company?->id ?? 0, $ledgerId);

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
     * Find a party ledger scoped strictly to the active company or abort 404.
     */
    protected function findCompanyLedger(int $companyId, int $ledgerId): TallyLedger
    {
        $ledger = $this->ledgerRepository->getModel()
            ->newQuery()
            ->where('tally_company_id', $companyId)
            ->where('id', $ledgerId)
            ->first();

        if (! $ledger instanceof TallyLedger) {
            abort(404, 'Tally party ledger not found.');
        }

        return $ledger;
    }
}
