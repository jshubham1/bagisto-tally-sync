<?php

namespace OpenTally\BagistoTallySync\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use OpenTally\BagistoTallySync\DataGrids\QuotationDataGrid;
use OpenTally\BagistoTallySync\Exceptions\OutboxValidationException;
use OpenTally\BagistoTallySync\Http\Requests\ConvertQuotationRequest;
use OpenTally\BagistoTallySync\Http\Requests\StoreQuotationRequest;
use OpenTally\BagistoTallySync\Models\TallyQuotation;
use OpenTally\BagistoTallySync\Repositories\TallyAdminPreferenceRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyUserAccessRepository;
use OpenTally\BagistoTallySync\Repositories\TallyLedgerRepository;
use OpenTally\BagistoTallySync\Repositories\TallyQuotationRepository;
use OpenTally\BagistoTallySync\Repositories\TallyStockItemRepository;
use OpenTally\BagistoTallySync\Services\QuotationService;

class QuotationController extends TallyAdminController
{
    /**
     * Create a new controller instance.
     */
    public function __construct(
        protected TallyCompanyRepository $companyRepository,
        protected TallyCompanyUserAccessRepository $accessRepository,
        protected TallyAdminPreferenceRepository $preferenceRepository,
        protected TallyQuotationRepository $quotationRepository,
        protected TallyLedgerRepository $ledgerRepository,
        protected TallyStockItemRepository $stockItemRepository,
        protected QuotationService $quotationService,
    ) {}

    /**
     * Display the Quotations studio or serve QuotationDataGrid AJAX rows.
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
            return datagrid(QuotationDataGrid::class)->process();
        }

        $accessible = $this->accessibleCompanies($this->companyRepository, $this->accessRepository);

        $chrome = $this->buildChromeContext($request, $company, $accessible, 'vouchers');

        $quotations = $company
            ? $this->quotationRepository->getModel()->newQuery()
                ->where('tally_company_id', $company->id)
                ->orderByDesc('id')
                ->limit(50)
                ->get()
            : collect();

        $ledgers = $company
            ? $this->ledgerRepository->getModel()->newQuery()
                ->where('tally_company_id', $company->id)
                ->where('primary_group', 'sundry_debtors')
                ->whereNull('deleted_in_tally_at')
                ->orderBy('name')
                ->get(['id', 'tally_guid', 'name', 'mobile', 'gstin'])
            : collect();

        $stockItems = $company
            ? $this->stockItemRepository->getModel()->newQuery()
                ->where('tally_company_id', $company->id)
                ->whereNull('deleted_in_tally_at')
                ->orderBy('name')
                ->get(['id', 'tally_guid', 'name', 'hsn_code', 'base_unit', 'gst_rate', 'standard_price', 'closing_rate'])
            : collect();

        return view('tally_sync::admin.quotations.index', array_merge($chrome, [
            'quotations' => $quotations,
            'ledgers' => $ledgers,
            'stockItems' => $stockItems,
            'defaultDate' => now('Asia/Kolkata')->format('Y-m-d'),
        ]));
    }

    /**
     * Create a new non-accounting quotation with exact integer-paise line totals.
     */
    public function store(StoreQuotationRequest $request): JsonResponse|RedirectResponse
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

        try {
            $quotation = $this->quotationService->create(
                $company,
                $request->validated(),
                (int) auth()->guard('admin')->id()
            );
        } catch (OutboxValidationException $exception) {
            if ($request->expectsJson()) {
                return response()->json([
                    'error' => $exception->errorCode,
                    'message' => $exception->getMessage(),
                ], $exception->statusCode);
            }

            return back()->withInput()->with('error', $exception->getMessage());
        }

        $message = tally_t('tally_sync::app.vouchers.quotation-created', ['number' => $quotation->quote_number]);

        if ($request->expectsJson()) {
            return response()->json([
                'quotation' => $quotation,
                'message' => $message,
            ], 201);
        }

        return back()->with('success', $message);
    }

    /**
     * Update an unconverted quotation and recalculate line and tax totals.
     */
    public function update(StoreQuotationRequest $request, int $id): JsonResponse|RedirectResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        $quotation = $this->findCompanyQuotation($company?->id ?? 0, $id);

        try {
            $updated = $this->quotationService->update($quotation, $request->validated());
        } catch (OutboxValidationException $exception) {
            if ($request->expectsJson()) {
                return response()->json([
                    'error' => $exception->errorCode,
                    'message' => $exception->getMessage(),
                ], $exception->statusCode);
            }

            return back()->with('error', $exception->getMessage());
        }

        $message = tally_t('tally_sync::app.vouchers.quotation-updated', ['number' => $updated->quote_number]);

        if ($request->expectsJson()) {
            return response()->json([
                'quotation' => $updated,
                'message' => $message,
            ]);
        }

        return back()->with('success', $message);
    }

    /**
     * Convert a quotation in one click into a Tally Sales Order or Sales Invoice outbox job.
     */
    public function convert(ConvertQuotationRequest $request, int $id): JsonResponse|RedirectResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        $quotation = $this->findCompanyQuotation($company?->id ?? 0, $id);

        $validated = $request->validated();

        $options = $validated;

        $companySettings = is_array($company->settings_json) ? $company->settings_json : [];

        if (isset($companySettings['default_sales_ledger_guid'])) {
            $options['sales_ledger_guid'] = $companySettings['default_sales_ledger_guid'];
        }

        try {
            $job = $validated['target'] === 'sales_order'
                ? $this->quotationService->convertToSalesOrder($quotation, $options, (int) auth()->guard('admin')->id())
                : $this->quotationService->convertToSalesInvoice($quotation, $options, (int) auth()->guard('admin')->id());
        } catch (OutboxValidationException $exception) {
            if ($request->expectsJson()) {
                return response()->json([
                    'error' => $exception->errorCode,
                    'message' => $exception->getMessage(),
                ], $exception->statusCode);
            }

            return back()->with('error', $exception->getMessage());
        }

        $message = tally_t('tally_sync::app.vouchers.quotation-converted', ['id' => $job->id]);

        if ($request->expectsJson()) {
            return response()->json([
                'job_id' => (int) $job->id,
                'entity_type' => $job->entity_type,
                'status' => $job->status,
                'message' => $message,
            ], 201);
        }

        return back()->with('success', $message);
    }

    /**
     * Cancel an unconverted quotation.
     */
    public function cancel(Request $request, int $id): JsonResponse|RedirectResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        $quotation = $this->findCompanyQuotation($company?->id ?? 0, $id);

        try {
            $updated = $this->quotationService->cancel($quotation);
        } catch (OutboxValidationException $exception) {
            if ($request->expectsJson()) {
                return response()->json([
                    'error' => $exception->errorCode,
                    'message' => $exception->getMessage(),
                ], $exception->statusCode);
            }

            return back()->with('error', $exception->getMessage());
        }

        $message = tally_t('tally_sync::app.vouchers.quotation-cancelled');

        if ($request->expectsJson()) {
            return response()->json([
                'quotation' => $updated,
                'message' => $message,
            ]);
        }

        return back()->with('success', $message);
    }

    /**
     * Find a quotation scoped strictly to the active company or abort 404.
     */
    protected function findCompanyQuotation(int $companyId, int $quotationId): TallyQuotation
    {
        $quotation = $this->quotationRepository->getModel()
            ->newQuery()
            ->where('tally_company_id', $companyId)
            ->where('id', $quotationId)
            ->first();

        if (! $quotation instanceof TallyQuotation) {
            abort(404, 'Tally quotation not found.');
        }

        return $quotation;
    }
}
