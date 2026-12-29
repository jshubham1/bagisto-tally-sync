<?php

namespace OpenTally\BagistoTallySync\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use OpenTally\BagistoTallySync\Exceptions\OutboxValidationException;
use OpenTally\BagistoTallySync\Http\Requests\CreateOutboxVoucherRequest;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Repositories\TallyAdminPreferenceRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyUserAccessRepository;
use OpenTally\BagistoTallySync\Repositories\TallyGodownRepository;
use OpenTally\BagistoTallySync\Repositories\TallyLedgerRepository;
use OpenTally\BagistoTallySync\Repositories\TallyStockGroupRepository;
use OpenTally\BagistoTallySync\Repositories\TallyStockItemRepository;
use OpenTally\BagistoTallySync\Services\OutboxWriteService;
use OpenTally\BagistoTallySync\Support\GstValidator;

class CreateVoucherController extends TallyAdminController
{
    /**
     * Map canonical entity types to default Tally voucher type names.
     *
     * @var array<string, string>
     */
    protected const DEFAULT_VOUCHER_NAMES = [
        'sales' => 'Sales',
        'quotation' => 'Sales Order',
        'sales_order' => 'Sales Order',
        'delivery_note' => 'Delivery Note',
        'credit_note' => 'Credit Note',
        'receipt' => 'Receipt',
        'purchase' => 'Purchase',
        'purchase_order' => 'Purchase Order',
        'receipt_note' => 'Receipt Note',
        'debit_note' => 'Debit Note',
        'payment' => 'Payment',
        'contra' => 'Contra',
        'journal' => 'Journal',
        'stock_journal' => 'Stock Journal',
    ];

    /**
     * Create a new controller instance.
     */
    public function __construct(
        protected TallyCompanyRepository $companyRepository,
        protected TallyCompanyUserAccessRepository $accessRepository,
        protected TallyAdminPreferenceRepository $preferenceRepository,
        protected TallyLedgerRepository $ledgerRepository,
        protected TallyStockItemRepository $stockItemRepository,
        protected TallyStockGroupRepository $stockGroupRepository,
        protected TallyGodownRepository $godownRepository,
        protected OutboxWriteService $outboxWriteService,
    ) {}

    /**
     * Render the 14-voucher and master creation composer populated with synced Tally masters.
     */
    public function create(Request $request): View
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        $accessible = $this->accessibleCompanies($this->companyRepository, $this->accessRepository);

        $chrome = $this->buildChromeContext($request, $company, $accessible, 'vouchers');

        $selectedType = (string) $request->input('entity_type', 'sales');

        $creatableTypes = array_values(array_diff(OutboxWriteService::ALLOWED_ENTITY_TYPES, ['voucher_cancel']));

        if (! in_array($selectedType, $creatableTypes, true)) {
            $selectedType = 'sales';
        }

        $ledgers = $company
            ? $this->ledgerRepository->getModel()->newQuery()
                ->where('tally_company_id', $company->id)
                ->whereNull('deleted_in_tally_at')
                ->orderBy('name')
                ->get(['id', 'tally_guid', 'name', 'primary_group', 'parent_group', 'gstin', 'state_name'])
            : collect();

        $stockItems = $company
            ? $this->stockItemRepository->getModel()->newQuery()
                ->where('tally_company_id', $company->id)
                ->whereNull('deleted_in_tally_at')
                ->orderBy('name')
                ->get(['id', 'tally_guid', 'name', 'part_no', 'base_unit', 'hsn_code', 'gst_rate', 'closing_qty', 'closing_rate', 'standard_price'])
            : collect();

        $stockGroups = $company
            ? $this->stockGroupRepository->getModel()->newQuery()
                ->where('tally_company_id', $company->id)
                ->whereNull('deleted_in_tally_at')
                ->orderBy('name')
                ->get(['id', 'tally_guid', 'name'])
            : collect();

        $godowns = $company
            ? $this->godownRepository->getModel()->newQuery()
                ->where('tally_company_id', $company->id)
                ->whereNull('deleted_in_tally_at')
                ->orderBy('name')
                ->get(['id', 'tally_guid', 'name'])
            : collect();

        return view('tally_sync::admin.vouchers.create', array_merge($chrome, [
            'selectedType' => $selectedType,
            'voucherTypes' => OutboxWriteService::VOUCHER_ENTITY_TYPES,
            'ledgers' => $ledgers,
            'stockItems' => $stockItems,
            'stockGroups' => $stockGroups,
            'godowns' => $godowns,
            'gstStates' => GstValidator::STATE_CODES,
            'defaultDate' => now('Asia/Kolkata')->format('Y-m-d'),
            'writePolicy' => is_array($company?->write_policy_json) ? $company->write_policy_json : config('tally-sync.default_write_policy', []),
            'companySettings' => is_array($company?->settings_json) ? $company->settings_json : [],
        ]));
    }

    /**
     * Run a non-mutating Dr/Cr and GST accounting impact dry-run preview.
     */
    public function preview(CreateOutboxVoucherRequest $request): JsonResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        if (! $company) {
            return response()->json(['error' => 'no_company', 'message' => 'No active Tally company selected.'], 422);
        }

        $validated = $request->validated();

        $entityType = (string) $validated['entity_type'];

        $payload = $this->normalizeOutboxPayload($company, $entityType, $validated);

        try {
            $preview = $this->outboxWriteService->previewAccountingImpact(
                $company,
                $entityType,
                $payload,
                (int) auth()->guard('admin')->id()
            );
        } catch (OutboxValidationException $exception) {
            return response()->json([
                'error' => $exception->errorCode,
                'message' => $exception->getMessage(),
                'details' => $exception->details,
            ], $exception->statusCode);
        }

        return response()->json([
            'preview' => $preview,
            'payload' => $payload,
        ]);
    }

    /**
     * Validate all 10 anti-corruption layers and queue the voucher or master into tally_outbox_jobs.
     */
    public function store(CreateOutboxVoucherRequest $request): JsonResponse|RedirectResponse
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

        $entityType = (string) $validated['entity_type'];

        $payload = $this->normalizeOutboxPayload($company, $entityType, $validated);

        try {
            $job = $this->outboxWriteService->enqueue(
                $company,
                $entityType,
                $payload,
                (int) auth()->guard('admin')->id(),
                $validated['idempotency_key'] ?? null,
                'admin_composer',
                null
            );
        } catch (OutboxValidationException $exception) {
            if ($request->expectsJson()) {
                return response()->json([
                    'error' => $exception->errorCode,
                    'message' => $exception->getMessage(),
                    'details' => $exception->details,
                ], $exception->statusCode);
            }

            return back()
                ->withInput()
                ->with('error', $exception->getMessage());
        }

        $message = tally_t('tally_sync::app.vouchers.queued-success', ['id' => $job->id]);

        if ($request->expectsJson()) {
            return response()->json([
                'job_id' => (int) $job->id,
                'status' => $job->status,
                'posting_mode' => $job->posting_mode,
                'remote_id' => $job->remote_id,
                'message' => $message,
            ], 201);
        }

        return redirect()
            ->route('admin.tally_sync.approvals.index')
            ->with('success', $message);
    }

    /**
     * Build a normalized outbox payload array for vouchers, party ledgers, or stock items.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    protected function normalizeOutboxPayload(TallyCompany $company, string $entityType, array $validated): array
    {
        if ($entityType === 'ledger') {
            return [
                'name' => $validated['master_name'] ?? $validated['party_name'] ?? '',
                'parent_group' => $validated['parent_group'] ?? 'Sundry Debtors',
                'party_gstin' => $validated['party_gstin'] ?? null,
                'state_name' => $validated['place_of_supply'] ?? $company->state_name,
                'mobile' => $validated['mobile'] ?? null,
                'email' => $validated['email'] ?? null,
                'address_text' => $validated['address_text'] ?? null,
                'opening_balance' => $validated['opening_balance'] ?? 0,
            ];
        }

        if ($entityType === 'stock_item') {
            return [
                'name' => $validated['master_name'] ?? '',
                'stock_group_name' => $validated['parent_group'] ?? 'Primary',
                'base_unit' => $validated['base_unit'] ?? 'NOS',
                'hsn_code' => $validated['hsn_code'] ?? null,
                'gst_rate' => $validated['gst_rate'] ?? 0,
            ];
        }

        $payload = [
            'voucher_type' => $validated['voucher_type'] ?? (self::DEFAULT_VOUCHER_NAMES[$entityType] ?? ucfirst($entityType)),
            'voucher_date' => $validated['voucher_date'] ?? now('Asia/Kolkata')->format('Y-m-d'),
            'reference_no' => $validated['reference_no'] ?? null,
            'party_ledger_guid' => $validated['party_ledger_guid'] ?? null,
            'party_name' => $validated['party_name'] ?? null,
            'party_gstin' => $validated['party_gstin'] ?? null,
            'place_of_supply' => $validated['place_of_supply'] ?? $company->state_name,
            'cost_centre_name' => $validated['cost_centre_name'] ?? null,
            'narration' => $validated['narration'] ?? null,
            'lines' => is_array($validated['lines'] ?? null) ? $validated['lines'] : [],
            'ledger_entries' => is_array($validated['ledger_entries'] ?? null) ? $validated['ledger_entries'] : [],
        ];

        if (isset($validated['posting_mode'])) {
            $payload['posting_mode'] = $validated['posting_mode'];
        }

        if (isset($validated['total_amount_paise'])) {
            $payload['total_amount_paise'] = (int) $validated['total_amount_paise'];
        } elseif (isset($validated['total_amount'])) {
            $payload['total_amount'] = $validated['total_amount'];
        }

        return $payload;
    }
}
