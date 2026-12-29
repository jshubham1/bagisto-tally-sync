<?php

namespace OpenTally\BagistoTallySync\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use OpenTally\BagistoTallySync\Exceptions\OutboxValidationException;
use OpenTally\BagistoTallySync\Http\Middleware\CheckCompanyPermission;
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
use OpenTally\BagistoTallySync\Support\PaiseFormatter;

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
     * Entity types that represent item-based invoices, orders, or challans.
     *
     * @var array<int, string>
     */
    protected const ITEM_VOUCHER_TYPES = [
        'sales',
        'sales_order',
        'delivery_note',
        'credit_note',
        'purchase',
        'purchase_order',
        'receipt_note',
        'debit_note',
    ];

    /**
     * Map friendly payment mode strings onto Tally BANKALLOCATIONS transaction types.
     *
     * @var array<string, array{transaction_type: string, transfer_mode: string}>
     */
    protected const BANK_PAYMENT_MODES = [
        'upi' => ['transaction_type' => 'e-Fund Transfer', 'transfer_mode' => 'UPI'],
        'neft' => ['transaction_type' => 'e-Fund Transfer', 'transfer_mode' => 'NEFT'],
        'rtgs' => ['transaction_type' => 'e-Fund Transfer', 'transfer_mode' => 'RTGS'],
        'imps' => ['transaction_type' => 'e-Fund Transfer', 'transfer_mode' => 'IMPS'],
        'cheque' => ['transaction_type' => 'Cheque', 'transfer_mode' => 'Cheque'],
        'cash' => ['transaction_type' => 'Cash', 'transfer_mode' => 'Cash'],
        'card' => ['transaction_type' => 'Card', 'transfer_mode' => 'Card'],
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

        $access = CheckCompanyPermission::resolveActiveAccess($request);

        $allowedTypes = CheckCompanyPermission::allowedVoucherTypesForAction($access, 'create');

        $permittedVoucherTypes = $allowedTypes === null
            ? OutboxWriteService::VOUCHER_ENTITY_TYPES
            : $allowedTypes;

        $selectedType = (string) $request->input('entity_type', $permittedVoucherTypes[0] ?? 'sales');

        $creatableTypes = array_values(array_diff(OutboxWriteService::ALLOWED_ENTITY_TYPES, ['voucher_cancel']));

        if (! in_array($selectedType, $creatableTypes, true)) {
            $selectedType = $permittedVoucherTypes[0] ?? 'sales';
        }

        if ($request->filled('entity_type')) {
            $this->assertCanPerformVoucherAction($request, $selectedType, 'create');
        }

        $accessible = $this->accessibleCompanies($this->companyRepository, $this->accessRepository);

        $chrome = $this->buildChromeContext($request, $company, $accessible, 'vouchers');

        $allowedLedgerGroups = CheckCompanyPermission::allowedLedgerGroups($access);

        $allowedStockGroups = CheckCompanyPermission::allowedStockGroups($access);

        $canViewPurchaseCost = CheckCompanyPermission::canViewPurchaseCost($access);

        $ledgers = collect();

        $bankLedgers = collect();

        $stockItems = collect();

        $stockGroups = collect();

        $godowns = collect();

        $outstandingBills = collect();

        if ($company) {
            $ledgerQuery = $this->ledgerRepository->getModel()->newQuery()
                ->where('tally_company_id', $company->id)
                ->whereNull('deleted_in_tally_at')
                ->orderBy('name');

            $allLedgers = $ledgerQuery->get(['id', 'tally_guid', 'name', 'primary_group', 'parent_group', 'gstin', 'state_name', 'mobile', 'email', 'address_text']);

            $ledgers = $allowedLedgerGroups === null
                ? $allLedgers
                : $allLedgers->filter(static fn ($ledger): bool => CheckCompanyPermission::matchesAllowedGroup(
                    $allowedLedgerGroups,
                    [$ledger->parent_group, $ledger->primary_group]
                ))->values();

            $bankLedgers = $allLedgers->where('primary_group', 'cash_bank')->values();

            $stockItemQuery = $this->stockItemRepository->getModel()->newQuery()
                ->where('tally_company_id', $company->id)
                ->whereNull('deleted_in_tally_at')
                ->orderBy('name');

            $stockItems = $stockItemQuery
                ->get(['id', 'tally_guid', 'name', 'part_no', 'stock_group_name', 'base_unit', 'hsn_code', 'gst_rate', 'closing_qty', 'closing_rate', 'standard_price'])
                ->filter(static fn ($item): bool => CheckCompanyPermission::matchesAllowedGroup($allowedStockGroups, [$item->stock_group_name]))
                ->map(static function ($item) use ($canViewPurchaseCost) {
                    if (! $canViewPurchaseCost) {
                        $item->setAttribute('closing_rate', null);
                    }

                    return $item;
                })
                ->values();

            $stockGroups = $this->stockGroupRepository->getModel()->newQuery()
                ->where('tally_company_id', $company->id)
                ->whereNull('deleted_in_tally_at')
                ->orderBy('name')
                ->get(['id', 'tally_guid', 'name'])
                ->filter(static fn ($group): bool => CheckCompanyPermission::matchesAllowedGroup($allowedStockGroups, [$group->name]))
                ->values();

            $godowns = $this->godownRepository->getModel()->newQuery()
                ->where('tally_company_id', $company->id)
                ->whereNull('deleted_in_tally_at')
                ->orderBy('name')
                ->get(['id', 'tally_guid', 'name']);

            $billsQuery = DB::table('tally_outstanding_bills')
                ->where('tally_company_id', $company->id)
                ->where('pending_amount', '!=', 0)
                ->orderBy('party_name')
                ->orderBy('due_date')
                ->limit(250);

            if ($allowedLedgerGroups !== null) {
                $allowedGuids = $ledgers->pluck('tally_guid')->all();

                if ($allowedGuids === []) {
                    $billsQuery->whereRaw('1 = 0');
                } else {
                    $billsQuery->whereIn('ledger_guid', $allowedGuids);
                }
            }

            $outstandingBills = $billsQuery->get([
                'ledger_guid',
                'party_name',
                'bill_name',
                'bill_type',
                'bill_date',
                'due_date',
                'pending_amount',
            ]);
        }

        return view('tally_sync::admin.vouchers.create', array_merge($chrome, [
            'selectedType' => $selectedType,
            'voucherTypes' => $permittedVoucherTypes,
            'ledgers' => $ledgers,
            'bankLedgers' => $bankLedgers,
            'stockItems' => $stockItems,
            'stockGroups' => $stockGroups,
            'godowns' => $godowns,
            'outstandingBills' => $outstandingBills,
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

        $requestedAction = strtolower(trim((string) ($validated['tally_action'] ?? $validated['action'] ?? 'create')));

        $this->assertCanPerformVoucherAction($request, $entityType, $requestedAction === 'alter' ? 'edit' : 'create');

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

        $requestedAction = strtolower(trim((string) ($validated['tally_action'] ?? $validated['action'] ?? 'create')));

        $this->assertCanPerformVoucherAction($request, $entityType, $requestedAction === 'alter' ? 'edit' : 'create');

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
                'payload' => $job->payload_json,
                'message' => $message,
            ], 201);
        }

        return redirect()
            ->route('admin.tally_sync.approvals.index')
            ->with('success', $message);
    }

    /**
     * Enforce voucher:<type>:<action> RBAC permissions before previewing or queueing writes.
     */
    protected function assertCanPerformVoucherAction(Request $request, string $entityType, string $action): void
    {
        $access = CheckCompanyPermission::resolveActiveAccess($request);

        if (! CheckCompanyPermission::allowsVoucherAction($access, $entityType, $action)) {
            abort(403, 'You do not have permission to perform this voucher action.');
        }
    }

    /**
     * Build a normalized outbox payload for all 14 vouchers, party ledgers, and stock items.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    protected function normalizeOutboxPayload(TallyCompany $company, string $entityType, array $validated): array
    {
        $rawAction = strtolower(trim((string) ($validated['tally_action'] ?? $validated['action'] ?? 'create')));

        $normalizedAction = match ($rawAction) {
            'alter' => 'Alter',
            'delete' => 'Delete',
            default => 'Create',
        };

        if ($entityType === 'ledger') {
            return $this->normalizeLedgerPayload($company, $validated, $normalizedAction);
        }

        if ($entityType === 'stock_item') {
            return $this->normalizeStockItemPayload($validated, $normalizedAction);
        }

        $voucherDate = (string) ($validated['voucher_date'] ?? now('Asia/Kolkata')->format('Y-m-d'));

        $gstin = $validated['gstin'] ?? $validated['party_gstin'] ?? null;

        $placeOfSupply = $validated['place_of_supply'] ?? $validated['state_name'] ?? $company->state_name;

        $lines = $this->normalizeInventoryLines(
            $entityType,
            is_array($validated['lines'] ?? null) ? $validated['lines'] : []
        );

        $ledgerEntries = $this->normalizeLedgerEntries(
            is_array($validated['ledger_entries'] ?? null) ? $validated['ledger_entries'] : [],
            $voucherDate
        );

        if (
            $ledgerEntries === []
            && $lines !== []
            && in_array($entityType, self::ITEM_VOUCHER_TYPES, true)
        ) {
            $ledgerEntries = $this->synthesizeItemInvoiceLedgerEntries(
                $company,
                $entityType,
                $validated,
                $lines,
                is_string($gstin) ? $gstin : null,
                is_string($placeOfSupply) ? $placeOfSupply : null
            );
        }

        $topBillAllocations = $this->normalizeBillAllocations(
            is_array($validated['bill_allocations'] ?? null) ? $validated['bill_allocations'] : [],
            null
        );

        if (
            $topBillAllocations !== []
            && $ledgerEntries !== []
        ) {
            $ledgerEntries = $this->attachTopBillAllocations($ledgerEntries, $topBillAllocations, $validated['party_name'] ?? null);
        }

        $topBankAllocations = $this->normalizeBankAllocations(
            is_array($validated['bank_allocations'] ?? null) ? $validated['bank_allocations'] : [],
            $voucherDate,
            $validated['party_name'] ?? null
        );

        if (
            $topBankAllocations !== []
            && $ledgerEntries !== []
        ) {
            $ledgerEntries = $this->attachTopBankAllocations($ledgerEntries, $topBankAllocations);
        }

        $origInvoiceNo = $validated['original_invoice_no'] ?? $validated['orig_vch_no'] ?? null;

        $origInvoiceDate = $validated['original_invoice_date'] ?? $validated['orig_vch_date'] ?? null;

        $gstReason = $validated['gst_reason'] ?? $validated['gst_reason_for_note'] ?? null;

        $payload = [
            'tally_action' => $normalizedAction,
            'action' => $normalizedAction,
            'voucher_type' => $validated['voucher_type'] ?? (self::DEFAULT_VOUCHER_NAMES[$entityType] ?? ucfirst($entityType)),
            'voucher_date' => $voucherDate,
            'reference_no' => $validated['reference_no'] ?? null,
            'reference_date' => $validated['reference_date'] ?? null,
            'party_ledger_guid' => $validated['party_ledger_guid'] ?? null,
            'party_name' => $validated['party_name'] ?? null,
            'party_gstin' => $gstin,
            'gstin' => $gstin,
            'place_of_supply' => $placeOfSupply,
            'cost_centre_name' => $validated['cost_centre_name'] ?? null,
            'narration' => $validated['narration'] ?? null,
            'original_invoice_no' => $origInvoiceNo,
            'orig_vch_no' => $origInvoiceNo,
            'original_invoice_date' => $origInvoiceDate,
            'orig_vch_date' => $origInvoiceDate,
            'gst_reason' => $gstReason,
            'gst_reason_for_note' => $gstReason,
            'bill_allocations' => $topBillAllocations,
            'bank_allocations' => $topBankAllocations,
            'lines' => $lines,
            'ledger_entries' => $ledgerEntries,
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

    /**
     * Normalize a Party or General Ledger payload emitting both PHP and Go-native wire keys.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    protected function normalizeLedgerPayload(TallyCompany $company, array $validated, string $tallyAction): array
    {
        $gstin = $validated['gstin'] ?? $validated['party_gstin'] ?? null;

        $stateName = $validated['state_name'] ?? $validated['place_of_supply'] ?? $company->state_name;

        $parentGroup = (string) ($validated['parent_group'] ?? 'Sundry Debtors');

        $addressLines = $this->normalizeAddressLines(
            $validated['address_lines'] ?? null,
            $validated['address_text'] ?? null
        );

        $addressText = $addressLines !== []
            ? implode("\n", $addressLines)
            : ($validated['address_text'] ?? null);

        $creditPeriod = $validated['bill_credit_period'] ?? null;

        if (
            $creditPeriod === null
            && isset($validated['credit_days'])
            && (int) $validated['credit_days'] > 0
        ) {
            $creditPeriod = ((int) $validated['credit_days']).' Days';
        }

        return [
            'tally_action' => $tallyAction,
            'action' => $tallyAction,
            'name' => $validated['master_name'] ?? $validated['party_name'] ?? '',
            'parent' => $parentGroup,
            'parent_group' => $parentGroup,
            'gstin' => $gstin,
            'party_gstin' => $gstin,
            'state' => $stateName,
            'state_name' => $stateName,
            'place_of_supply' => $stateName,
            'country' => $validated['country'] ?? 'India',
            'pincode' => $validated['pincode'] ?? null,
            'gst_registration_type' => $validated['gst_registration_type'] ?? ($gstin !== null ? 'Regular' : 'Unregistered'),
            'is_bill_wise_on' => (bool) ($validated['is_bill_wise_on'] ?? true),
            'bill_credit_period' => $creditPeriod,
            'mobile' => $validated['mobile'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'email' => $validated['email'] ?? null,
            'address_lines' => $addressLines,
            'address_text' => $addressText,
            'opening_balance' => $validated['opening_balance'] ?? 0,
            'target_tally_guid' => $validated['target_tally_guid'] ?? null,
        ];
    }

    /**
     * Normalize a Stock Item master create or alter payload with both PHP and Go keys.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    protected function normalizeStockItemPayload(array $validated, string $tallyAction): array
    {
        $parentGroup = (string) ($validated['parent_group'] ?? 'Primary');

        $baseUnit = (string) ($validated['base_unit'] ?? 'NOS');

        $gstRate = (float) ($validated['gst_rate'] ?? 0);

        return [
            'tally_action' => $tallyAction,
            'action' => $tallyAction,
            'name' => $validated['master_name'] ?? '',
            'parent' => $parentGroup,
            'stock_group_name' => $parentGroup,
            'category_name' => $validated['category_name'] ?? null,
            'base_unit' => $baseUnit,
            'base_units' => $baseUnit,
            'part_no' => $validated['part_no'] ?? null,
            'hsn_code' => $validated['hsn_code'] ?? null,
            'hsn_description' => $validated['hsn_description'] ?? null,
            'gst_rate' => $gstRate,
            'igst_rate' => $gstRate,
            'gst_applicable' => $gstRate > 0 || ! empty($validated['hsn_code']),
            'gst_type_of_supply' => $validated['gst_type_of_supply'] ?? 'Goods',
            'taxability' => $validated['taxability'] ?? 'Taxable',
            'opening_qty' => $validated['opening_qty'] ?? 0,
            'opening_rate' => $validated['opening_rate'] ?? 0,
            'target_tally_guid' => $validated['target_tally_guid'] ?? null,
        ];
    }

    /**
     * Normalize multi-line address text or string arrays into clean non-empty address_lines.
     *
     * @return array<int, string>
     */
    protected function normalizeAddressLines(mixed $linesInput, mixed $textInput): array
    {
        $raw = [];

        if (is_array($linesInput)) {
            foreach ($linesInput as $line) {
                if (is_string($line) && trim($line) !== '') {
                    $raw[] = trim($line);
                }
            }
        } elseif (is_string($textInput) && trim($textInput) !== '') {
            $split = preg_split('/\r\n|\r|\n/', $textInput) ?: [];

            foreach ($split as $line) {
                if (trim($line) !== '') {
                    $raw[] = trim($line);
                }
            }
        }

        return array_values($raw);
    }

    /**
     * Normalize inventory lines for Item Invoices, Orders, Challans, and Stock Journals.
     *
     * @param  array<int, array<string, mixed>>  $rawLines
     * @return array<int, array<string, mixed>>
     */
    protected function normalizeInventoryLines(string $entityType, array $rawLines): array
    {
        $isInwardDefault = in_array($entityType, ['purchase', 'purchase_order', 'receipt_note', 'credit_note'], true);

        $normalized = [];

        foreach ($rawLines as $line) {
            if (! is_array($line)) {
                continue;
            }

            $qty = max(0.0, (float) ($line['qty'] ?? $line['billed_qty'] ?? $line['actual_qty'] ?? 0));

            $ratePaise = array_key_exists('rate_paise', $line) && $line['rate_paise'] !== null
                ? (int) $line['rate_paise']
                : PaiseFormatter::fromDecimal((string) ($line['rate'] ?? '0'));

            $discountPct = max(0.0, min(100.0, (float) ($line['discount_pct'] ?? 0)));

            $gstRate = max(0.0, min(100.0, (float) ($line['gst_rate'] ?? 0)));

            $grossPaise = (int) round($qty * $ratePaise);

            $netPaise = max(0, $grossPaise - (int) round($grossPaise * ($discountPct / 100)));

            $direction = isset($line['direction']) ? strtolower(trim((string) $line['direction'])) : null;

            $isDeemedPositive = $entityType === 'stock_journal'
                ? $direction === 'in'
                : $isInwardDefault;

            if (array_key_exists('amount_paise', $line) && $line['amount_paise'] !== null) {
                $signedAmountPaise = (int) $line['amount_paise'];
            } elseif (array_key_exists('amount', $line) && $line['amount'] !== null) {
                $absPaise = abs(PaiseFormatter::fromDecimal((string) $line['amount']));
                $signedAmountPaise = $isDeemedPositive ? -$absPaise : $absPaise;
            } else {
                $signedAmountPaise = $isDeemedPositive ? -$netPaise : $netPaise;
            }

            $unit = (string) (($line['unit'] ?? '') !== '' ? $line['unit'] : 'NOS');

            $qtyString = rtrim(rtrim(number_format($qty, 4, '.', ''), '0'), '.');

            $batches = [];

            if (
                ! empty($line['godown_name'])
                || ! empty($line['batch_name'])
                || ! empty($line['order_no'])
                || ! empty($line['tracking_number'])
            ) {
                $batches[] = [
                    'godown_name' => $line['godown_name'] ?? null,
                    'batch_name' => $line['batch_name'] ?? null,
                    'order_no' => $line['order_no'] ?? null,
                    'order_due_date' => $line['order_due_date'] ?? null,
                    'tracking_number' => $line['tracking_number'] ?? null,
                    'actual_qty' => trim($qtyString.' '.$unit),
                    'billed_qty' => trim($qtyString.' '.$unit),
                    'amount_paise' => $signedAmountPaise,
                ];
            }

            $normalized[] = [
                'stock_item_guid' => $line['stock_item_guid'] ?? null,
                'stock_item_name' => (string) ($line['stock_item_name'] ?? ''),
                'godown_name' => $line['godown_name'] ?? null,
                'batch_name' => $line['batch_name'] ?? null,
                'direction' => $direction,
                'unit' => $unit,
                'qty' => round($qty, 4),
                'billed_qty' => round($qty, 4),
                'actual_qty' => round($qty, 4),
                'rate' => PaiseFormatter::toDecimal($ratePaise),
                'rate_paise' => $ratePaise,
                'discount_pct' => round($discountPct, 2),
                'hsn_code' => $line['hsn_code'] ?? null,
                'gst_rate' => round($gstRate, 2),
                'is_deemed_positive' => $isDeemedPositive,
                'amount_paise' => $signedAmountPaise,
                'taxable_paise' => abs($signedAmountPaise),
                'accounting_ledger_name' => $line['accounting_ledger_name'] ?? null,
                'order_no' => $line['order_no'] ?? null,
                'order_due_date' => $line['order_due_date'] ?? null,
                'tracking_number' => $line['tracking_number'] ?? null,
                'batches' => $batches,
            ];
        }

        return $normalized;
    }

    /**
     * Normalize nested bill_allocations and bank_allocations inside submitted ledger entries.
     *
     * @param  array<int, array<string, mixed>>  $entries
     * @return array<int, array<string, mixed>>
     */
    protected function normalizeLedgerEntries(array $entries, string $voucherDate): array
    {
        $normalized = [];

        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $signIsDebit = isset($entry['is_debit'])
                ? (bool) $entry['is_debit']
                : ((int) ($entry['signed_amount_paise'] ?? 0) < 0);

            if (is_array($entry['bill_allocations'] ?? null)) {
                $entry['bill_allocations'] = $this->normalizeBillAllocations($entry['bill_allocations'], $signIsDebit);
            }

            if (is_array($entry['bank_allocations'] ?? null)) {
                $entry['bank_allocations'] = $this->normalizeBankAllocations($entry['bank_allocations'], $voucherDate, null);
            }

            $normalized[] = $entry;
        }

        return $normalized;
    }

    /**
     * Normalize bill-by-bill allocations (Agst Ref, New Ref, Advance, On Account) in integer paise.
     *
     * @param  array<int, array<string, mixed>>  $allocations
     * @return array<int, array<string, mixed>>
     */
    protected function normalizeBillAllocations(array $allocations, ?bool $isDebit): array
    {
        $normalized = [];

        foreach ($allocations as $alloc) {
            if (! is_array($alloc)) {
                continue;
            }

            $name = trim((string) ($alloc['name'] ?? $alloc['bill_name'] ?? ''));

            if ($name === '') {
                continue;
            }

            $rawPaise = array_key_exists('signed_amount_paise', $alloc) && $alloc['signed_amount_paise'] !== null
                ? (int) $alloc['signed_amount_paise']
                : (array_key_exists('amount_paise', $alloc) && $alloc['amount_paise'] !== null
                    ? (int) $alloc['amount_paise']
                    : PaiseFormatter::fromDecimal((string) ($alloc['amount'] ?? '0')));

            $signedPaise = $isDebit === null
                ? $rawPaise
                : ($isDebit ? -abs($rawPaise) : abs($rawPaise));

            $normalized[] = [
                'name' => $name,
                'bill_name' => $name,
                'bill_type' => (string) ($alloc['bill_type'] ?? 'Agst Ref'),
                'bill_credit_period' => $alloc['bill_credit_period'] ?? null,
                'amount_paise' => $signedPaise,
                'signed_amount_paise' => $signedPaise,
            ];
        }

        return $normalized;
    }

    /**
     * Normalize bank instrument allocations (UPI, NEFT, RTGS, Cheque, Cash) for Tally XML.
     *
     * @param  array<int, array<string, mixed>>  $allocations
     * @return array<int, array<string, mixed>>
     */
    protected function normalizeBankAllocations(array $allocations, string $voucherDate, ?string $defaultFavouring): array
    {
        $normalized = [];

        foreach ($allocations as $alloc) {
            if (! is_array($alloc)) {
                continue;
            }

            $modeKey = strtolower(trim((string) ($alloc['payment_mode'] ?? $alloc['transaction_type'] ?? '')));

            $mapped = self::BANK_PAYMENT_MODES[$modeKey] ?? [
                'transaction_type' => (string) ($alloc['transaction_type'] ?? $alloc['payment_mode'] ?? 'e-Fund Transfer'),
                'transfer_mode' => (string) ($alloc['transfer_mode'] ?? $alloc['payment_mode'] ?? ''),
            ];

            $instrumentNo = $alloc['instrument_number'] ?? $alloc['cheque_no'] ?? $alloc['utr_no'] ?? null;

            $amountPaise = array_key_exists('amount_paise', $alloc) && $alloc['amount_paise'] !== null
                ? (int) $alloc['amount_paise']
                : PaiseFormatter::fromDecimal((string) ($alloc['amount'] ?? '0'));

            $date = (string) ($alloc['date'] ?? $alloc['instrument_date'] ?? $voucherDate);

            $normalized[] = [
                'date' => $date,
                'instrument_date' => (string) ($alloc['instrument_date'] ?? $date),
                'payment_mode' => $alloc['payment_mode'] ?? $mapped['transfer_mode'],
                'transaction_type' => $mapped['transaction_type'],
                'transfer_mode' => $alloc['transfer_mode'] ?? $mapped['transfer_mode'],
                'bank_ledger_name' => $alloc['bank_ledger_name'] ?? null,
                'bank_ledger_guid' => $alloc['bank_ledger_guid'] ?? null,
                'instrument_number' => $instrumentNo,
                'payment_favouring' => $alloc['payment_favouring'] ?? $defaultFavouring,
                'amount_paise' => $amountPaise,
            ];
        }

        return $normalized;
    }

    /**
     * Attach top-level bill_allocations onto the party ledger entry with matching Dr/Cr sign.
     *
     * @param  array<int, array<string, mixed>>  $ledgerEntries
     * @param  array<int, array<string, mixed>>  $topBillAllocations
     * @return array<int, array<string, mixed>>
     */
    protected function attachTopBillAllocations(array $ledgerEntries, array $topBillAllocations, ?string $partyName): array
    {
        $targetIndex = null;

        foreach ($ledgerEntries as $idx => $entry) {
            if (! empty($entry['is_party_ledger'])) {
                $targetIndex = $idx;

                break;
            }

            if (
                $partyName !== null
                && strcasecmp((string) ($entry['ledger_name'] ?? ''), $partyName) === 0
            ) {
                $targetIndex = $idx;
            }
        }

        if ($targetIndex === null) {
            $targetIndex = 0;
        }

        if (empty($ledgerEntries[$targetIndex]['bill_allocations'])) {
            $entryIsDebit = isset($ledgerEntries[$targetIndex]['is_debit'])
                ? (bool) $ledgerEntries[$targetIndex]['is_debit']
                : ((int) ($ledgerEntries[$targetIndex]['signed_amount_paise'] ?? 0) < 0);

            $ledgerEntries[$targetIndex]['bill_allocations'] = $this->normalizeBillAllocations(
                $topBillAllocations,
                $entryIsDebit
            );
        }

        return $ledgerEntries;
    }

    /**
     * Attach top-level bank_allocations onto the matching bank or non-party ledger entry.
     *
     * @param  array<int, array<string, mixed>>  $ledgerEntries
     * @param  array<int, array<string, mixed>>  $topBankAllocations
     * @return array<int, array<string, mixed>>
     */
    protected function attachTopBankAllocations(array $ledgerEntries, array $topBankAllocations): array
    {
        $preferredBank = strtolower(trim((string) ($topBankAllocations[0]['bank_ledger_name'] ?? '')));

        $targetIndex = null;

        foreach ($ledgerEntries as $idx => $entry) {
            if (
                $preferredBank !== ''
                && strtolower(trim((string) ($entry['ledger_name'] ?? ''))) === $preferredBank
            ) {
                $targetIndex = $idx;

                break;
            }

            if (
                $targetIndex === null
                && empty($entry['is_party_ledger'])
            ) {
                $targetIndex = $idx;
            }
        }

        if (
            $targetIndex !== null
            && empty($ledgerEntries[$targetIndex]['bank_allocations'])
        ) {
            $ledgerEntries[$targetIndex]['bank_allocations'] = $topBankAllocations;
        }

        return $ledgerEntries;
    }

    /**
     * Synthesize zero-sum accounting entries from item-invoice lines when none were supplied manually.
     *
     * @param  array<string, mixed>  $validated
     * @param  array<int, array<string, mixed>>  $lines
     * @return array<int, array<string, mixed>>
     */
    protected function synthesizeItemInvoiceLedgerEntries(
        TallyCompany $company,
        string $entityType,
        array $validated,
        array $lines,
        ?string $partyGstin,
        ?string $placeOfSupply,
    ): array {
        $taxablePaise = 0;

        $taxPaise = 0;

        foreach ($lines as $line) {
            $lineTaxable = abs((int) ($line['taxable_paise'] ?? $line['amount_paise'] ?? 0));

            $lineGstRate = (float) ($line['gst_rate'] ?? 0);

            $taxablePaise += $lineTaxable;

            $taxPaise += (int) round($lineTaxable * ($lineGstRate / 100));
        }

        $grandTotalPaise = $taxablePaise + $taxPaise;

        if ($grandTotalPaise <= 0) {
            return [];
        }

        $partyDebited = in_array($entityType, ['sales', 'sales_order', 'delivery_note', 'debit_note'], true);

        $isPurchaseSide = in_array($entityType, ['purchase', 'purchase_order', 'receipt_note', 'debit_note'], true);

        $partyName = (string) ($validated['party_name'] ?? 'Cash');

        $partySigned = $partyDebited ? -$grandTotalPaise : $grandTotalPaise;

        $counterSigned = $partyDebited ? $taxablePaise : -$taxablePaise;

        $taxSign = $partyDebited ? 1 : -1;

        $isInterState = GstValidator::isInterState(
            $company->gstin,
            $company->state_name,
            $partyGstin,
            $placeOfSupply
        ) ?? false;

        $entries = [
            [
                'ledger_guid' => $validated['party_ledger_guid'] ?? null,
                'ledger_name' => $partyName,
                'is_party_ledger' => true,
                'is_debit' => $partyDebited,
                'signed_amount_paise' => $partySigned,
            ],
            [
                'ledger_guid' => null,
                'ledger_name' => $isPurchaseSide ? 'Purchase Accounts' : 'Sales Accounts',
                'is_party_ledger' => false,
                'is_debit' => ! $partyDebited,
                'signed_amount_paise' => $counterSigned,
            ],
        ];

        if ($taxPaise > 0) {
            if ($isInterState) {
                $entries[] = [
                    'ledger_guid' => null,
                    'ledger_name' => $isPurchaseSide ? 'Input IGST' : 'Output IGST',
                    'is_party_ledger' => false,
                    'is_debit' => $taxSign < 0,
                    'tax_type' => 'igst',
                    'signed_amount_paise' => $taxSign * $taxPaise,
                ];
            } else {
                $cgstPaise = intdiv($taxPaise, 2);

                $sgstPaise = $taxPaise - $cgstPaise;

                $entries[] = [
                    'ledger_guid' => null,
                    'ledger_name' => $isPurchaseSide ? 'Input CGST' : 'Output CGST',
                    'is_party_ledger' => false,
                    'is_debit' => $taxSign < 0,
                    'tax_type' => 'cgst',
                    'signed_amount_paise' => $taxSign * $cgstPaise,
                ];

                $entries[] = [
                    'ledger_guid' => null,
                    'ledger_name' => $isPurchaseSide ? 'Input SGST' : 'Output SGST',
                    'is_party_ledger' => false,
                    'is_debit' => $taxSign < 0,
                    'tax_type' => 'sgst',
                    'signed_amount_paise' => $taxSign * $sgstPaise,
                ];
            }
        }

        return $entries;
    }
}
