<?php

namespace OpenTally\BagistoTallySync\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use OpenTally\BagistoTallySync\Http\Middleware\CheckCompanyPermission;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Repositories\TallyAdminPreferenceRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyUserAccessRepository;
use OpenTally\BagistoTallySync\Repositories\TallyLedgerRepository;
use OpenTally\BagistoTallySync\Repositories\TallyVoucherRepository;
use OpenTally\BagistoTallySync\Services\AgeingService;
use OpenTally\BagistoTallySync\Services\AnalyticsService;
use OpenTally\BagistoTallySync\Services\PdfRendererService;
use OpenTally\BagistoTallySync\Services\ReportSnapshotService;
use OpenTally\BagistoTallySync\Support\PaiseFormatter;
use OpenTally\BagistoTallySync\Support\TallyLocale;

class ReportController extends TallyAdminController
{
    /**
     * Map restricted financial reports to their required tally_company_user_access capability.
     *
     * @var array<string, string>
     */
    protected const REPORT_CAPABILITIES = [
        'profit_and_loss' => 'can_view_pnl',
        'balance_sheet' => 'can_view_balance_sheet',
        'trial_balance' => 'can_view_trial_balance',
        'cash_bank' => 'can_view_cash_bank',
        'cash_flow' => 'can_view_cash_bank',
    ];

    /**
     * Supported non-snapshot SQL mirror and compliance report identifiers.
     *
     * @var array<int, string>
     */
    protected const COMPUTED_REPORTS = [
        'day_book',
        'cash_bank',
        'expenses',
        'voucher_register',
        'gst_summary',
        'monthly_business_report',
    ];

    /**
     * Maximum invoice rows rendered inline per GSTR section in HTML unless all=1 is requested.
     *
     * @var int
     */
    protected const GST_INVOICE_HTML_LIMIT = 100;

    /**
     * Maximum HSN summary rows rendered inline in HTML unless all=1 is requested.
     *
     * @var int
     */
    protected const GST_HSN_HTML_LIMIT = 250;

    /**
     * Maximum voucher rows rendered inline in the HTML Day Book unless all=1 is requested.
     *
     * @var int
     */
    protected const DAY_BOOK_HTML_LIMIT = 200;

    /**
     * Create a new controller instance.
     */
    public function __construct(
        protected TallyCompanyRepository $companyRepository,
        protected TallyCompanyUserAccessRepository $accessRepository,
        protected TallyAdminPreferenceRepository $preferenceRepository,
        protected TallyVoucherRepository $voucherRepository,
        protected TallyLedgerRepository $ledgerRepository,
        protected ReportSnapshotService $reportSnapshotService,
        protected AnalyticsService $analyticsService,
        protected AgeingService $ageingService,
        protected PdfRendererService $pdfRendererService,
    ) {}

    /**
     * Display the tabbed 35+ Livekeeping Financial, Inventory, and GST Reports Hub.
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

        $chrome = $this->buildChromeContext($request, $company, $accessible, 'reports');

        $period = $this->analyticsService->resolveIndianFyRange(
            $request->input('fy'),
            $request->input('from'),
            $request->input('to'),
            null,
            $request->input('period_mode')
        );

        $snapshots = $company
            ? $this->reportSnapshotService->listAvailableSnapshots((int) $company->id)
            : [];

        return view('tally_sync::admin.reports.index', array_merge($chrome, [
            'period' => $period,
            'snapshots' => $snapshots,
        ]));
    }

    /**
     * Render a specific authoritative Tally XML snapshot or live SQL mirror report.
     */
    public function show(Request $request, string $reportType): View|JsonResponse
    {
        $this->assertSupportedReportType($reportType);

        $requiredCapability = self::REPORT_CAPABILITIES[$reportType] ?? null;

        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository,
            $requiredCapability
        );

        if (! $company) {
            abort(404, 'No active Tally company found.');
        }

        $period = $this->analyticsService->resolveIndianFyRange(
            $request->input('fy'),
            $request->input('from'),
            $request->input('to'),
            null,
            $request->input('period_mode')
        );

        $access = CheckCompanyPermission::resolveActiveAccess($request);

        $canViewPurchaseCost = CheckCompanyPermission::canViewPurchaseCost($access);

        $showAll = $request->boolean('all');

        $data = $this->compileReportData(
            $company,
            $reportType,
            $period,
            $request,
            $canViewPurchaseCost,
            $showAll
        );

        if ($request->expectsJson()) {
            $structuredReport = $this->pdfRendererService->normalizeReportTables($reportType, $data);

            return response()->json([
                'report_type' => $reportType,
                'period' => $period,
                'data' => $data,
                'structured' => $structuredReport,
            ]);
        }

        $displayOptions = $showAll
            ? []
            : [
                'gst_invoice_limit' => self::GST_INVOICE_HTML_LIMIT,
                'gst_hsn_limit' => self::GST_HSN_HTML_LIMIT,
                'export_urls' => $this->buildSectionExportUrls($reportType, $period, $request),
                'show_all_url' => $request->fullUrlWithQuery(['all' => '1']),
            ];

        $structuredReport = $this->pdfRendererService->normalizeReportTables($reportType, $data, $displayOptions);

        $accessible = $this->accessibleCompanies($this->companyRepository, $this->accessRepository);

        $chrome = $this->buildChromeContext($request, $company, $accessible, 'reports');

        return view('tally_sync::admin.reports.show', array_merge($chrome, [
            'reportType' => $reportType,
            'period' => $period,
            'reportData' => $data,
            'structuredReport' => $structuredReport,
            'canViewPurchaseCost' => $canViewPurchaseCost,
            'axis' => (string) $request->input('axis', 'party'),
            'registerType' => (string) $request->input('voucher_type', 'sales'),
        ]));
    }

    /**
     * Export any report as CA-ready CSV, JSON (for GST), or branded PDF.
     */
    public function export(Request $request, string $reportType): Response
    {
        $this->assertSupportedReportType($reportType);

        $requiredCapability = self::REPORT_CAPABILITIES[$reportType] ?? null;

        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository,
            $requiredCapability
        );

        if (! $company) {
            abort(404, 'No active Tally company found.');
        }

        $period = $this->analyticsService->resolveIndianFyRange(
            $request->input('fy'),
            $request->input('from'),
            $request->input('to'),
            null,
            $request->input('period_mode')
        );

        $access = CheckCompanyPermission::resolveActiveAccess($request);

        $canViewPurchaseCost = CheckCompanyPermission::canViewPurchaseCost($access);

        $format = strtolower(trim((string) $request->input('format', 'csv')));

        $locale = TallyLocale::normalize((string) $request->input('locale', TallyLocale::code()));

        if (
            $reportType === 'gst_summary'
            && $format !== 'pdf'
        ) {
            if ($format === 'json') {
                $json = $this->analyticsService->exportGstJson((int) $company->id, $period['from'], $period['to']);

                return response($json, 200, [
                    'Content-Type' => 'application/json',
                    'Content-Disposition' => "attachment; filename=\"gst-summary-{$period['from']}-{$period['to']}.json\"",
                ]);
            }

            $section = in_array($request->input('section'), ['gstr1', 'gstr2', 'hsn'], true)
                ? (string) $request->input('section')
                : 'gstr1';

            $csv = $this->analyticsService->exportGstCsv((int) $company->id, $period['from'], $period['to'], $section);

            return response($csv, 200, [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => "attachment; filename=\"{$section}-{$period['from']}-{$period['to']}.csv\"",
            ]);
        }

        if (
            $reportType === 'monthly_business_report'
            || $format === 'pdf'
        ) {
            $data = $this->compileReportData($company, $reportType, $period, $request, $canViewPurchaseCost);

            if ($reportType === 'monthly_business_report') {
                $pdfBytes = $this->pdfRendererService->renderMonthlyReportPdf($company, $data, $locale);
            } else {
                $pdfBytes = $this->pdfRendererService->renderFinancialReportPdf(
                    $company,
                    $reportType,
                    $period,
                    $data,
                    $locale
                );
            }

            return response($pdfBytes, 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => "attachment; filename=\"{$reportType}-{$period['from']}-{$period['to']}.pdf\"",
            ]);
        }

        $data = $this->compileReportData($company, $reportType, $period, $request, $canViewPurchaseCost, true);

        $csv = $this->buildCsvFromReportData($reportType, $data);

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$reportType}-{$period['from']}-{$period['to']}.csv\"",
        ]);
    }

    /**
     * Signal the linked Windows connector to refresh authoritative Tally XML report snapshots.
     */
    public function refresh(Request $request): JsonResponse|RedirectResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        if (! $company) {
            abort(404, 'No active Tally company found.');
        }

        $this->reportSnapshotService->requestRefresh($company);

        $message = tally_t('tally_sync::app.reports.refresh-queued');

        if ($request->expectsJson()) {
            return response()->json([
                'company_id' => (int) $company->id,
                'status' => 'queued',
                'message' => $message,
            ]);
        }

        return back()->with('success', $message);
    }

    /**
     * Verify that a requested report identifier belongs to allowlisted Tally or computed reports.
     */
    protected function assertSupportedReportType(string $reportType): void
    {
        $allowedSnapshots = (array) config('tally-sync.allowed_report_types', []);

        if (
            ! in_array($reportType, $allowedSnapshots, true)
            && ! in_array($reportType, self::COMPUTED_REPORTS, true)
        ) {
            abort(404, 'Unsupported Tally report type.');
        }
    }

    /**
     * Compile the structured dataset for either an authoritative snapshot or SQL mirror report.
     *
     * @param  array{from: string, to: string, fy_label: string}  $period
     * @return array<string, mixed>
     */
    protected function compileReportData(
        TallyCompany $company,
        string $reportType,
        array $period,
        Request $request,
        bool $canViewPurchaseCost = true,
        bool $includeAllRows = false,
    ): array {
        $companyId = (int) $company->id;

        if ($reportType === 'day_book') {
            $baseQuery = $this->voucherRepository->getModel()
                ->newQuery()
                ->where('tally_company_id', $companyId)
                ->whereNull('deleted_in_tally_at')
                ->whereBetween('voucher_date', [$period['from'], $period['to']]);

            $totalCount = (clone $baseQuery)->count();

            $totalsQuery = clone $baseQuery;

            if (! $canViewPurchaseCost) {
                $totalsQuery->whereNotIn('voucher_type_parent', ['purchase', 'purchase_order', 'receipt_note', 'debit_note']);
            }

            $totalValueSum = $totalsQuery
                ->selectRaw('COALESCE(SUM(ABS(total_amount)), 0) as sum_abs_total')
                ->value('sum_abs_total');

            $totalValuePaise = PaiseFormatter::fromDecimal((string) ($totalValueSum ?? '0'));

            $rowsQuery = (clone $baseQuery)
                ->orderByDesc('voucher_date')
                ->orderByDesc('id');

            if (! $includeAllRows) {
                $rowsQuery->limit(self::DAY_BOOK_HTML_LIMIT);
            }

            $rows = $rowsQuery
                ->get(['id', 'voucher_date', 'voucher_type', 'voucher_type_parent', 'voucher_number', 'party_name', 'total_amount', 'is_optional', 'is_cancelled'])
                ->map(static function ($row) use ($canViewPurchaseCost): array {
                    $arr = $row->toArray();

                    if (
                        ! $canViewPurchaseCost
                        && in_array((string) ($arr['voucher_type_parent'] ?? ''), ['purchase', 'purchase_order', 'receipt_note', 'debit_note'], true)
                    ) {
                        $arr['total_amount'] = null;
                    }

                    return $arr;
                })
                ->all();

            return [
                'mode' => 'day_book',
                'total_count' => $totalCount,
                'total_value_paise' => $totalValuePaise,
                'rows' => $rows,
            ];
        }

        if ($reportType === 'cash_bank') {
            $ledgers = $this->ledgerRepository->getModel()
                ->newQuery()
                ->where('tally_company_id', $companyId)
                ->where('primary_group', 'cash_bank')
                ->whereNull('deleted_in_tally_at')
                ->orderBy('name')
                ->get(['id', 'tally_guid', 'name', 'parent_group', 'opening_balance', 'closing_balance'])
                ->toArray();

            return ['mode' => 'cash_bank', 'rows' => $ledgers];
        }

        if ($reportType === 'expenses') {
            return array_merge(
                ['mode' => 'expenses'],
                $this->analyticsService->expensesBreakdown($companyId, $period['from'], $period['to'])
            );
        }

        if ($reportType === 'gst_summary') {
            return array_merge(
                ['mode' => 'gst_summary'],
                $this->analyticsService->gstSummary($companyId, $period['from'], $period['to'])
            );
        }

        if ($reportType === 'monthly_business_report') {
            return [
                'mode' => 'monthly_business_report',
                'month_label' => $period['fy_label'],
                'period_from' => $period['from'],
                'period_to' => $period['to'],
                'kpis' => $this->analyticsService->dashboardKpis($companyId, $period['from'], $period['to']),
                'top_customers' => $this->analyticsService->topCustomers($companyId, $period['from'], $period['to'], 10),
                'top_items' => $this->analyticsService->topItems($companyId, $period['from'], $period['to'], 10),
                'ageing' => $this->ageingService->computeAgeing($companyId, 'receivable', $period['to']),
                'gst' => $this->analyticsService->gstSummary($companyId, $period['from'], $period['to']),
            ];
        }

        if ($reportType === 'voucher_register') {
            return $this->compileMultiAxisVoucherRegister($companyId, $period, $request, $canViewPurchaseCost);
        }

        $snapshot = $this->reportSnapshotService->getLatestSnapshot($companyId, $reportType);

        return [
            'mode' => 'snapshot',
            'snapshot' => $snapshot,
        ];
    }

    /**
     * Slice any of the 8 voucher registers by party, item, ledger group, stock group, month, or type.
     *
     * @param  array{from: string, to: string, fy_label: string}  $period
     * @return array<string, mixed>
     */
    protected function compileMultiAxisVoucherRegister(
        int $companyId,
        array $period,
        Request $request,
        bool $canViewPurchaseCost = true,
    ): array {
        $voucherType = (string) $request->input('voucher_type', 'sales');

        $allowedTypes = [
            'sales',
            'purchase',
            'receipt',
            'payment',
            'credit_note',
            'debit_note',
            'sales_order',
            'purchase_order',
            'journal',
            'contra',
            'all',
        ];

        if (! in_array($voucherType, $allowedTypes, true)) {
            $voucherType = 'sales';
        }

        if (
            ! $canViewPurchaseCost
            && in_array($voucherType, ['purchase', 'purchase_order', 'debit_note'], true)
        ) {
            abort(403, 'Purchase cost visibility permission is required.');
        }

        $axis = (string) $request->input('axis', 'party');

        if (! in_array($axis, ['party', 'item', 'ledger_group', 'stock_group', 'month', 'type'], true)) {
            $axis = 'party';
        }

        if (
            $axis === 'item'
            || $axis === 'stock_group'
        ) {
            $query = DB::table('tally_voucher_lines as tvl')
                ->join('tally_vouchers as tv', 'tv.id', '=', 'tvl.tally_voucher_id')
                ->leftJoin('tally_stock_items as tsi', static function ($join): void {
                    $join->on('tsi.tally_company_id', '=', 'tvl.tally_company_id')
                        ->on('tsi.tally_guid', '=', 'tvl.stock_item_guid');
                })
                ->where('tv.tally_company_id', $companyId)
                ->where('tv.is_cancelled', false)
                ->where('tv.is_optional', false)
                ->whereNull('tv.deleted_in_tally_at')
                ->whereBetween('tv.voucher_date', [$period['from'], $period['to']]);

            if ($voucherType !== 'all') {
                $query->where('tv.voucher_type_parent', $voucherType);
            }

            if ($axis === 'stock_group') {
                $rows = $query
                    ->select([
                        DB::raw("COALESCE(tsi.stock_group_name, 'Unclassified') as label"),
                        DB::raw('COUNT(DISTINCT tv.id) as entry_count'),
                        DB::raw('COALESCE(SUM(tvl.billed_qty), 0) as total_qty'),
                        DB::raw('COALESCE(SUM(tvl.amount), 0) as total_amount'),
                    ])
                    ->groupBy([DB::raw("COALESCE(tsi.stock_group_name, 'Unclassified')")])
                    ->orderByDesc('total_amount')
                    ->limit(100)
                    ->get();
            } else {
                $rows = $query
                    ->select([
                        'tvl.stock_item_name as label',
                        DB::raw('COUNT(DISTINCT tv.id) as entry_count'),
                        DB::raw('COALESCE(SUM(tvl.billed_qty), 0) as total_qty'),
                        DB::raw('COALESCE(SUM(tvl.amount), 0) as total_amount'),
                    ])
                    ->groupBy(['tvl.stock_item_name'])
                    ->orderByDesc('total_amount')
                    ->limit(100)
                    ->get();
            }
        } else {
            $query = DB::table('tally_vouchers as tv')
                ->where('tv.tally_company_id', $companyId)
                ->where('tv.is_cancelled', false)
                ->where('tv.is_optional', false)
                ->whereNull('tv.deleted_in_tally_at')
                ->whereBetween('tv.voucher_date', [$period['from'], $period['to']]);

            if ($voucherType !== 'all') {
                $query->where('tv.voucher_type_parent', $voucherType);
            }

            if ($axis === 'month') {
                $monthExpr = db_grammar()->dateFormat('tv.voucher_date', '%Y-%m');

                $rows = $query
                    ->select([
                        DB::raw("{$monthExpr} as label"),
                        DB::raw('COUNT(*) as entry_count'),
                        DB::raw('COALESCE(SUM(tv.total_amount), 0) as total_amount'),
                    ])
                    ->groupBy([DB::raw($monthExpr)])
                    ->orderBy('label')
                    ->get();
            } elseif ($axis === 'type') {
                $rows = $query
                    ->select([
                        'tv.voucher_type as label',
                        DB::raw('COUNT(*) as entry_count'),
                        DB::raw('COALESCE(SUM(tv.total_amount), 0) as total_amount'),
                    ])
                    ->groupBy(['tv.voucher_type'])
                    ->orderByDesc('total_amount')
                    ->get();
            } elseif ($axis === 'ledger_group') {
                $rows = $query
                    ->leftJoin('tally_ledgers as tl', static function ($join): void {
                        $join->on('tl.tally_company_id', '=', 'tv.tally_company_id')
                            ->on('tl.tally_guid', '=', 'tv.party_ledger_guid');
                    })
                    ->select([
                        DB::raw("COALESCE(tl.parent_group, 'Unclassified') as label"),
                        DB::raw('COUNT(*) as entry_count'),
                        DB::raw('COALESCE(SUM(tv.total_amount), 0) as total_amount'),
                    ])
                    ->groupBy([DB::raw("COALESCE(tl.parent_group, 'Unclassified')")])
                    ->orderByDesc('total_amount')
                    ->limit(100)
                    ->get();
            } else {
                $rows = $query
                    ->select([
                        DB::raw("COALESCE(tv.party_name, 'Cash / General') as label"),
                        DB::raw('COUNT(*) as entry_count'),
                        DB::raw('COALESCE(SUM(tv.total_amount), 0) as total_amount'),
                    ])
                    ->groupBy([DB::raw("COALESCE(tv.party_name, 'Cash / General')")])
                    ->orderByDesc('total_amount')
                    ->limit(100)
                    ->get();
            }
        }

        return [
            'mode' => 'voucher_register',
            'voucher_type' => $voucherType,
            'axis' => $axis,
            'rows' => $rows->map(static fn ($row): array => [
                'label' => (string) $row->label,
                'entry_count' => (int) $row->entry_count,
                'total_qty' => isset($row->total_qty) ? (string) $row->total_qty : null,
                'total_amount' => PaiseFormatter::formatInrDecimal((string) $row->total_amount),
                'raw_amount' => (string) $row->total_amount,
            ])->all(),
        ];
    }

    /**
     * Serialize compiled report rows into a clean downloadable CSV document.
     *
     * @param  array<string, mixed>  $data
     */
    protected function buildCsvFromReportData(string $reportType, array $data): string
    {
        $handle = fopen('php://temp', 'r+');

        if ($handle === false) {
            return '';
        }

        if ($data['mode'] === 'snapshot') {
            fputcsv($handle, ['Report', 'Key', 'Value']);

            $payload = is_array($data['snapshot']['payload'] ?? null)
                ? $data['snapshot']['payload']
                : [];

            foreach ($payload as $key => $value) {
                fputcsv($handle, [
                    $reportType,
                    (string) $key,
                    is_scalar($value) ? (string) $value : (string) json_encode($value),
                ]);
            }
        } elseif ($data['mode'] === 'expenses') {
            fputcsv($handle, ['Ledger', 'Group', 'Classification', 'Amount']);

            foreach (($data['items'] ?? []) as $item) {
                fputcsv($handle, [
                    $item['ledger_name'] ?? '',
                    $item['parent_group'] ?? '',
                    $item['classification'] ?? '',
                    $item['amount_decimal'] ?? '0.00',
                ]);
            }
        } elseif ($data['mode'] === 'voucher_register') {
            fputcsv($handle, ['Dimension', 'Entries', 'Total Amount']);

            foreach (($data['rows'] ?? []) as $row) {
                fputcsv($handle, [
                    $row['label'] ?? '',
                    $row['entry_count'] ?? 0,
                    $row['raw_amount'] ?? '0.00',
                ]);
            }
        } else {
            $rows = is_array($data['rows'] ?? null) ? $data['rows'] : [];

            if ($rows !== []) {
                fputcsv($handle, array_keys((array) $rows[0]));

                foreach ($rows as $row) {
                    fputcsv($handle, array_map(
                        static fn ($v): string => is_scalar($v) ? (string) $v : (string) json_encode($v),
                        array_values((array) $row)
                    ));
                }
            }
        }

        rewind($handle);

        $csv = (string) stream_get_contents($handle);

        fclose($handle);

        return $csv;
    }

    /**
     * Build direct full-export download URLs used in inline truncation banners.
     *
     * @param  array{from: string, to: string, fy_label: string}  $period
     * @return array<string, string>
     */
    protected function buildSectionExportUrls(string $reportType, array $period, Request $request): array
    {
        if ($reportType === 'gst_summary') {
            return [
                'gstr1' => route('admin.tally_sync.reports.export', [
                    'reportType' => 'gst_summary',
                    'format' => 'csv',
                    'section' => 'gstr1',
                    'from' => $period['from'],
                    'to' => $period['to'],
                ]),
                'gstr2' => route('admin.tally_sync.reports.export', [
                    'reportType' => 'gst_summary',
                    'format' => 'csv',
                    'section' => 'gstr2',
                    'from' => $period['from'],
                    'to' => $period['to'],
                ]),
                'hsn' => route('admin.tally_sync.reports.export', [
                    'reportType' => 'gst_summary',
                    'format' => 'csv',
                    'section' => 'hsn',
                    'from' => $period['from'],
                    'to' => $period['to'],
                ]),
            ];
        }

        return [
            'csv' => route('admin.tally_sync.reports.export', [
                'reportType' => $reportType,
                'format' => 'csv',
                'from' => $period['from'],
                'to' => $period['to'],
                'axis' => (string) $request->input('axis', 'party'),
                'voucher_type' => (string) $request->input('voucher_type', 'sales'),
            ]),
        ];
    }

    /**
     * Render structured printable HTML tables for PDF export of any Tally or SQL report.
     *
     * @param  array{from: string, to: string, fy_label: string}  $period
     * @param  array<string, mixed>  $data
     */
    protected function buildGenericReportPdfHtml(
        TallyCompany $company,
        string $reportType,
        array $period,
        array $data,
        string $locale,
    ): string {
        return $this->pdfRendererService->renderFinancialReportHtml(
            $company,
            $reportType,
            $period,
            $data,
            $locale
        );
    }
}
