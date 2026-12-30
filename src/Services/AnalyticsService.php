<?php

namespace OpenTally\BagistoTallySync\Services;

use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Models\TallyLedger;
use OpenTally\BagistoTallySync\Repositories\TallyLedgerRepository;
use OpenTally\BagistoTallySync\Repositories\TallyPartyNoteRepository;
use OpenTally\BagistoTallySync\Support\GstValidator;
use OpenTally\BagistoTallySync\Support\PaiseFormatter;
use OpenTally\BagistoTallySync\Support\SignPresenter;

class AnalyticsService
{
    /**
     * Create a new service instance.
     */
    public function __construct(
        protected TallyLedgerRepository $ledgerRepository,
        protected TallyPartyNoteRepository $partyNoteRepository,
        protected AgeingService $ageingService,
    ) {}

    /**
     * Resolve an Indian financial year (Apr 1 to Mar 31) or explicit custom date window.
     *
     * @return array{from: string, to: string, fy_label: string}
     */
    public function resolveIndianFyRange(
        ?string $fy = null,
        ?string $from = null,
        ?string $to = null,
        ?Carbon $referenceDate = null,
        ?string $periodMode = null,
    ): array {
        $fyClean = $fy !== null && trim($fy) !== '' ? trim($fy) : null;

        $fromClean = $from !== null && trim($from) !== '' ? trim($from) : null;

        $toClean = $to !== null && trim($to) !== '' ? trim($to) : null;

        $modeClean = strtolower(trim((string) ($periodMode ?? '')));

        $hasValidDates = $fromClean !== null
            && $toClean !== null
            && preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromClean) === 1
            && preg_match('/^\d{4}-\d{2}-\d{2}$/', $toClean) === 1;

        $hasValidFy = $fyClean !== null
            && preg_match('/^(\d{4})[-_\/]?(\d{2,4})?$/', $fyClean, $matches) === 1;

        if (
            $hasValidDates
            && (
                $modeClean === 'custom'
                || ! $hasValidFy
            )
        ) {
            $start = $fromClean <= $toClean ? $fromClean : $toClean;

            $end = $fromClean <= $toClean ? $toClean : $fromClean;

            return [
                'from' => $start,
                'to' => $end,
                'fy_label' => "{$start} to {$end}",
            ];
        }

        if ($hasValidFy) {
            $startYear = (int) $matches[1];
        } else {
            $now = ($referenceDate ?? Carbon::now('Asia/Kolkata'))->copy();

            $startYear = $now->month >= 4 ? $now->year : $now->year - 1;
        }

        $endYear = $startYear + 1;

        $shortEnd = substr((string) $endYear, -2);

        return [
            'from' => sprintf('%04d-04-01', $startYear),
            'to' => sprintf('%04d-03-31', $endYear),
            'fy_label' => sprintf('FY %04d-%s', $startYear, $shortEnd),
        ];
    }

    /**
     * Resolve quick dashboard date presets in Asia/Kolkata timezone.
     *
     * @return array{from: string, to: string, fy_label: string}|null
     */
    public function resolvePeriodPreset(?string $preset, ?Carbon $referenceDate = null): ?array
    {
        $key = strtolower(trim((string) ($preset ?? '')));

        if ($key === '') {
            return null;
        }

        $now = ($referenceDate ?? Carbon::now('Asia/Kolkata'))->copy()->setTimezone('Asia/Kolkata');

        $currentFyStart = $now->month >= 4 ? $now->year : $now->year - 1;

        return match ($key) {
            'today' => [
                'from' => $now->format('Y-m-d'),
                'to' => $now->format('Y-m-d'),
                'fy_label' => 'Today ('.$now->format('d M Y').')',
            ],
            'yesterday' => [
                'from' => $now->copy()->subDay()->format('Y-m-d'),
                'to' => $now->copy()->subDay()->format('Y-m-d'),
                'fy_label' => 'Yesterday ('.$now->copy()->subDay()->format('d M Y').')',
            ],
            'this_week' => [
                'from' => $now->copy()->startOfWeek()->format('Y-m-d'),
                'to' => $now->format('Y-m-d'),
                'fy_label' => 'This Week',
            ],
            'this_month' => [
                'from' => $now->copy()->startOfMonth()->format('Y-m-d'),
                'to' => $now->copy()->endOfMonth()->format('Y-m-d'),
                'fy_label' => $now->format('F Y'),
            ],
            'this_quarter' => [
                'from' => $now->copy()->firstOfQuarter()->format('Y-m-d'),
                'to' => $now->copy()->lastOfQuarter()->format('Y-m-d'),
                'fy_label' => 'Q'.$now->quarter.' '.$now->year,
            ],
            'current_fy' => $this->resolveIndianFyRange(sprintf('%04d-%s', $currentFyStart, substr((string) ($currentFyStart + 1), -2)), null, null, $now),
            'last_fy' => $this->resolveIndianFyRange(sprintf('%04d-%s', $currentFyStart - 1, substr((string) $currentFyStart, -2)), null, null, $now),
            default => null,
        };
    }

    /**
     * Build a chronological ledger statement with running Dr/Cr balances on every row.
     *
     * @return array<string, mixed>
     */
    public function buildLedgerStatementData(
        TallyCompany $company,
        TallyLedger $ledger,
        string $from,
        string $to,
        string $mode = 'summary',
    ): array {
        $resolvedMode = $mode === 'detailed' ? 'detailed' : 'summary';

        $baseOpeningPaise = PaiseFormatter::fromDecimal((string) ($ledger->opening_balance ?? '0'));

        $priorQuery = DB::table('tally_voucher_ledger_entries as tvle')
            ->join('tally_vouchers as tv', 'tv.id', '=', 'tvle.tally_voucher_id')
            ->where('tv.tally_company_id', $company->id)
            ->where('tv.is_cancelled', false)
            ->where('tv.is_optional', false)
            ->whereNull('tv.deleted_in_tally_at')
            ->where('tv.voucher_date', '<', $from);

        $this->applyLedgerIdentityMatch(
            $priorQuery,
            'tvle.ledger_guid',
            'tvle.ledger_name',
            (string) $ledger->tally_guid,
            (string) $ledger->name
        );

        $booksFrom = $company->books_from?->format('Y-m-d');

        if ($booksFrom !== null) {
            $priorQuery->where('tv.voucher_date', '>=', $booksFrom);
        }

        $priorSum = $priorQuery->sum('tvle.signed_amount');

        $priorPaise = PaiseFormatter::fromDecimal((string) ($priorSum ?: '0'));

        $periodOpeningPaise = $baseOpeningPaise + $priorPaise;

        $rowsQuery = DB::table('tally_voucher_ledger_entries as tvle')
            ->join('tally_vouchers as tv', 'tv.id', '=', 'tvle.tally_voucher_id')
            ->select([
                'tv.id as voucher_id',
                'tv.voucher_date',
                'tv.voucher_type',
                'tv.voucher_number',
                'tv.narration',
                'tvle.entry_index',
                'tvle.signed_amount',
            ])
            ->where('tv.tally_company_id', $company->id)
            ->where('tv.is_cancelled', false)
            ->where('tv.is_optional', false)
            ->whereNull('tv.deleted_in_tally_at')
            ->whereBetween('tv.voucher_date', [$from, $to]);

        $this->applyLedgerIdentityMatch(
            $rowsQuery,
            'tvle.ledger_guid',
            'tvle.ledger_name',
            (string) $ledger->tally_guid,
            (string) $ledger->name
        );

        $rows = $rowsQuery
            ->orderBy('tv.voucher_date')
            ->orderBy('tv.id')
            ->orderBy('tvle.entry_index')
            ->get();

        $runningPaise = $periodOpeningPaise;

        $totalDebitPaise = 0;

        $totalCreditPaise = 0;

        $entries = [];

        foreach ($rows as $row) {
            $paise = PaiseFormatter::fromDecimal((string) $row->signed_amount);

            $runningPaise += $paise;

            $debitPaise = $paise < 0 ? abs($paise) : 0;

            $creditPaise = $paise > 0 ? $paise : 0;

            $totalDebitPaise += $debitPaise;

            $totalCreditPaise += $creditPaise;

            $entries[] = [
                'voucher_id' => (int) $row->voucher_id,
                'voucher_date' => (string) $row->voucher_date,
                'voucher_type' => (string) $row->voucher_type,
                'voucher_number' => (string) ($row->voucher_number ?? ''),
                'narration' => $resolvedMode === 'detailed'
                    ? (string) ($row->narration ?? '')
                    : (string) $row->voucher_type,
                'signed_amount_paise' => $paise,
                'debit_paise' => $debitPaise,
                'credit_paise' => $creditPaise,
                'debit' => $debitPaise > 0 ? PaiseFormatter::formatInr($debitPaise) : '',
                'credit' => $creditPaise > 0 ? PaiseFormatter::formatInr($creditPaise) : '',
                'running_balance_paise' => $runningPaise,
                'running_balance' => SignPresenter::presentFromPaise($runningPaise),
                'running_balance_polarity' => SignPresenter::polarity($runningPaise),
            ];
        }

        return [
            'mode' => $resolvedMode,
            'period_from' => $from,
            'period_to' => $to,
            'opening_balance_paise' => $periodOpeningPaise,
            'opening_balance_display' => SignPresenter::presentFromPaise($periodOpeningPaise),
            'total_debit_paise' => $totalDebitPaise,
            'total_debit_display' => PaiseFormatter::formatInr($totalDebitPaise),
            'total_credit_paise' => $totalCreditPaise,
            'total_credit_display' => PaiseFormatter::formatInr($totalCreditPaise),
            'closing_balance_paise' => $runningPaise,
            'closing_balance_display' => SignPresenter::presentFromPaise($runningPaise),
            'ledger_closing_balance_display' => SignPresenter::presentFromDecimal((string) $ledger->closing_balance),
            'entries' => $entries,
        ];
    }

    /**
     * Compute 360-degree Livekeeping dashboard KPI tiles for a company and date range.
     *
     * @return array<string, mixed>
     */
    public function dashboardKpis(int $companyId, string $from, string $to): array
    {
        $voucherTotals = DB::table('tally_vouchers')
            ->select([
                'voucher_type_parent',
                DB::raw('COUNT(*) as voucher_count'),
                DB::raw('COALESCE(SUM(total_amount), 0) as sum_total'),
                DB::raw('COALESCE(SUM(taxable_amount), 0) as sum_taxable'),
                DB::raw('COALESCE(SUM(tax_amount), 0) as sum_tax'),
            ])
            ->where('tally_company_id', $companyId)
            ->where('is_cancelled', false)
            ->where('is_optional', false)
            ->whereNull('deleted_in_tally_at')
            ->whereBetween('voucher_date', [$from, $to])
            ->groupBy('voucher_type_parent')
            ->get()
            ->keyBy('voucher_type_parent');

        $ledgerBalances = DB::table('tally_ledgers')
            ->select([
                'primary_group',
                DB::raw('COUNT(*) as ledger_count'),
                DB::raw('COALESCE(SUM(closing_balance), 0) as net_closing'),
            ])
            ->where('tally_company_id', $companyId)
            ->whereNull('deleted_in_tally_at')
            ->groupBy('primary_group')
            ->get()
            ->keyBy('primary_group');

        $extractVoucherKpi = static function (string $parent) use ($voucherTotals): array {
            $row = $voucherTotals->get($parent);

            $paise = $row !== null ? PaiseFormatter::fromDecimal((string) $row->sum_total) : 0;

            return [
                'count' => $row !== null ? (int) $row->voucher_count : 0,
                'amount_paise' => $paise,
                'amount_decimal' => PaiseFormatter::toDecimal($paise),
                'formatted' => PaiseFormatter::formatInr($paise),
            ];
        };

        $receivablesRaw = $ledgerBalances->get('sundry_debtors');
        $receivablesPaise = $receivablesRaw !== null
            ? max(0, -PaiseFormatter::fromDecimal((string) $receivablesRaw->net_closing))
            : 0;

        $payablesRaw = $ledgerBalances->get('sundry_creditors');
        $payablesPaise = $payablesRaw !== null
            ? max(0, PaiseFormatter::fromDecimal((string) $payablesRaw->net_closing))
            : 0;

        $cashBankRaw = $ledgerBalances->get('cash_bank');
        $cashBankPaise = $cashBankRaw !== null
            ? -PaiseFormatter::fromDecimal((string) $cashBankRaw->net_closing)
            : 0;

        $expensesSummary = $this->expensesBreakdown($companyId, $from, $to);

        return [
            'period' => [
                'from' => $from,
                'to' => $to,
            ],
            'sales' => $extractVoucherKpi('sales'),
            'purchase' => $extractVoucherKpi('purchase'),
            'receipts' => $extractVoucherKpi('receipt'),
            'payments' => $extractVoucherKpi('payment'),
            'credit_notes' => $extractVoucherKpi('credit_note'),
            'debit_notes' => $extractVoucherKpi('debit_note'),
            'sales_orders' => $extractVoucherKpi('sales_order'),
            'purchase_orders' => $extractVoucherKpi('purchase_order'),
            'delivery_notes' => $extractVoucherKpi('delivery_note'),
            'receipt_notes' => $extractVoucherKpi('receipt_note'),
            'receivables' => [
                'count' => $receivablesRaw !== null ? (int) $receivablesRaw->ledger_count : 0,
                'amount_paise' => $receivablesPaise,
                'amount_decimal' => PaiseFormatter::toDecimal($receivablesPaise),
                'formatted' => PaiseFormatter::formatInr($receivablesPaise),
            ],
            'payables' => [
                'count' => $payablesRaw !== null ? (int) $payablesRaw->ledger_count : 0,
                'amount_paise' => $payablesPaise,
                'amount_decimal' => PaiseFormatter::toDecimal($payablesPaise),
                'formatted' => PaiseFormatter::formatInr($payablesPaise),
            ],
            'cash_bank' => [
                'count' => $cashBankRaw !== null ? (int) $cashBankRaw->ledger_count : 0,
                'amount_paise' => $cashBankPaise,
                'amount_decimal' => PaiseFormatter::toDecimal($cashBankPaise),
                'formatted' => PaiseFormatter::formatInr($cashBankPaise),
            ],
            'expenses' => [
                'total_paise' => $expensesSummary['total_paise'],
                'total_decimal' => PaiseFormatter::toDecimal($expensesSummary['total_paise']),
                'direct_paise' => $expensesSummary['direct_paise'],
                'indirect_paise' => $expensesSummary['indirect_paise'],
                'formatted' => PaiseFormatter::formatInr($expensesSummary['total_paise']),
            ],
        ];
    }

    /**
     * Build multi-DB comparative time-series chart data grouped by month or day.
     *
     * @return array<int, array<string, mixed>>
     */
    public function comparativeSeries(
        int $companyId,
        string $from,
        string $to,
        string $granularity = 'month',
    ): array {
        $format = $granularity === 'day' ? '%Y-%m-%d' : '%Y-%m';

        $periodExpr = db_grammar()->dateFormat('voucher_date', $format);

        $rows = DB::table('tally_vouchers')
            ->select([
                DB::raw("{$periodExpr} as period_bucket"),
                'voucher_type_parent',
                DB::raw('COALESCE(SUM(total_amount), 0) as sum_total'),
                DB::raw('COUNT(*) as voucher_count'),
            ])
            ->where('tally_company_id', $companyId)
            ->where('is_cancelled', false)
            ->where('is_optional', false)
            ->whereNull('deleted_in_tally_at')
            ->whereIn('voucher_type_parent', ['sales', 'purchase', 'receipt', 'payment'])
            ->whereBetween('voucher_date', [$from, $to])
            ->groupBy([DB::raw($periodExpr), 'voucher_type_parent'])
            ->orderBy('period_bucket')
            ->get();

        $buckets = [];

        foreach ($rows as $row) {
            $bucketKey = (string) $row->period_bucket;

            if (! isset($buckets[$bucketKey])) {
                $buckets[$bucketKey] = [
                    'period' => $bucketKey,
                    'sales_paise' => 0,
                    'purchase_paise' => 0,
                    'receipt_paise' => 0,
                    'payment_paise' => 0,
                ];
            }

            $paise = PaiseFormatter::fromDecimal((string) $row->sum_total);

            $metricKey = ((string) $row->voucher_type_parent).'_paise';

            if (array_key_exists($metricKey, $buckets[$bucketKey])) {
                $buckets[$bucketKey][$metricKey] = $paise;
            }
        }

        return array_values($buckets);
    }

    /**
     * Return top customers ranked by non-cancelled, non-optional sales value.
     *
     * @return array<int, array<string, mixed>>
     */
    public function topCustomers(int $companyId, string $from, string $to, int $limit = 10): array
    {
        return $this->topPartiesByVoucherType($companyId, 'sales', $from, $to, $limit);
    }

    /**
     * Return top suppliers ranked by non-cancelled, non-optional purchase value.
     *
     * @return array<int, array<string, mixed>>
     */
    public function topSuppliers(int $companyId, string $from, string $to, int $limit = 10): array
    {
        return $this->topPartiesByVoucherType($companyId, 'purchase', $from, $to, $limit);
    }

    /**
     * Return top selling stock items ranked by billed sales value.
     *
     * @return array<int, array<string, mixed>>
     */
    public function topItems(int $companyId, string $from, string $to, int $limit = 10): array
    {
        $rows = DB::table('tally_voucher_lines as tvl')
            ->join('tally_vouchers as tv', 'tv.id', '=', 'tvl.tally_voucher_id')
            ->select([
                'tvl.stock_item_guid',
                'tvl.stock_item_name',
                DB::raw('COALESCE(SUM(tvl.billed_qty), 0) as total_qty'),
                DB::raw('COALESCE(SUM(tvl.amount), 0) as total_amount'),
                DB::raw('COUNT(DISTINCT tv.id) as invoice_count'),
            ])
            ->where('tv.tally_company_id', $companyId)
            ->where('tv.voucher_type_parent', 'sales')
            ->where('tv.is_cancelled', false)
            ->where('tv.is_optional', false)
            ->whereNull('tv.deleted_in_tally_at')
            ->whereBetween('tv.voucher_date', [$from, $to])
            ->groupBy(['tvl.stock_item_guid', 'tvl.stock_item_name'])
            ->orderByDesc('total_amount')
            ->limit(max(1, min(100, $limit)))
            ->get();

        $stockGuids = $rows->pluck('stock_item_guid')->filter()->unique()->values()->all();

        $stockIdsByGuid = $stockGuids !== []
            ? DB::table('tally_stock_items')
                ->where('tally_company_id', $companyId)
                ->whereIn('tally_guid', $stockGuids)
                ->pluck('id', 'tally_guid')
            : collect();

        $unresolvedItemNames = [];

        foreach ($rows as $row) {
            $hasGuidMatch = $row->stock_item_guid !== null
                && $stockIdsByGuid->get($row->stock_item_guid) !== null;

            $lowerName = mb_strtolower(trim((string) $row->stock_item_name));

            if (
                ! $hasGuidMatch
                && $lowerName !== ''
            ) {
                $unresolvedItemNames[] = $lowerName;
            }
        }

        $unresolvedItemNames = array_values(array_unique($unresolvedItemNames));

        $fallbackStockByLowerName = [];

        if ($unresolvedItemNames !== []) {
            $placeholders = implode(', ', array_fill(0, count($unresolvedItemNames), '?'));

            $fallbackItems = DB::table('tally_stock_items')
                ->select(['id', 'tally_guid', 'name'])
                ->where('tally_company_id', $companyId)
                ->whereNull('deleted_in_tally_at')
                ->whereRaw("LOWER(name) IN ({$placeholders})", $unresolvedItemNames)
                ->get();

            foreach ($fallbackItems as $item) {
                $fallbackStockByLowerName[mb_strtolower(trim((string) $item->name))] = [
                    'id' => (int) $item->id,
                    'guid' => (string) $item->tally_guid,
                ];
            }
        }

        $result = [];

        foreach ($rows as $row) {
            $paise = PaiseFormatter::fromDecimal((string) $row->total_amount);

            $itemId = $row->stock_item_guid !== null
                ? ($stockIdsByGuid->get($row->stock_item_guid) !== null ? (int) $stockIdsByGuid->get($row->stock_item_guid) : null)
                : null;

            $itemGuid = $row->stock_item_guid;

            if ($itemId === null) {
                $fallback = $fallbackStockByLowerName[mb_strtolower(trim((string) $row->stock_item_name))] ?? null;

                if ($fallback !== null) {
                    $itemId = $fallback['id'];

                    $itemGuid = $itemGuid ?? $fallback['guid'];
                }
            }

            $result[] = [
                'stock_item_id' => $itemId,
                'stock_item_guid' => $itemGuid,
                'stock_item_name' => (string) $row->stock_item_name,
                'total_qty' => number_format((float) $row->total_qty, 4, '.', ''),
                'total_amount_paise' => $paise,
                'total_amount_decimal' => PaiseFormatter::toDecimal($paise),
                'invoice_count' => (int) $row->invoice_count,
            ];
        }

        return $result;
    }

    /**
     * Identify sundry debtor customers with no active sales in the last 30/60/90/120 days.
     *
     * @return array<int, array<string, mixed>>
     */
    public function inactiveCustomers(
        int $companyId,
        int $days = 30,
        ?string $asOfDate = null,
        int $limit = 50,
    ): array {
        $asOf = $asOfDate !== null ? Carbon::parse($asOfDate)->startOfDay() : Carbon::now('Asia/Kolkata')->startOfDay();

        $cutoff = $asOf->copy()->subDays(max(1, $days))->format('Y-m-d');

        $lastSales = DB::table('tally_vouchers')
            ->select([
                'party_ledger_guid',
                DB::raw('MAX(voucher_date) as last_sale_date'),
            ])
            ->where('tally_company_id', $companyId)
            ->where('voucher_type_parent', 'sales')
            ->where('is_cancelled', false)
            ->where('is_optional', false)
            ->whereNull('deleted_in_tally_at')
            ->whereNotNull('party_ledger_guid')
            ->groupBy('party_ledger_guid');

        $rows = DB::table('tally_ledgers as tl')
            ->leftJoinSub($lastSales, 'ls', static function ($join): void {
                $join->on('ls.party_ledger_guid', '=', 'tl.tally_guid');
            })
            ->select([
                'tl.id',
                'tl.tally_guid',
                'tl.name',
                'tl.mobile',
                'tl.closing_balance',
                'ls.last_sale_date',
            ])
            ->where('tl.tally_company_id', $companyId)
            ->where('tl.primary_group', 'sundry_debtors')
            ->whereNull('tl.deleted_in_tally_at')
            ->where(static function ($query) use ($cutoff): void {
                $query->whereNull('ls.last_sale_date')
                    ->orWhere('ls.last_sale_date', '<', $cutoff);
            })
            ->orderBy('ls.last_sale_date')
            ->orderBy('tl.name')
            ->limit(max(1, min(200, $limit)))
            ->get();

        $result = [];

        foreach ($rows as $row) {
            $daysInactive = $row->last_sale_date !== null
                ? (int) Carbon::parse((string) $row->last_sale_date)->diffInDays($asOf)
                : null;

            $result[] = [
                'ledger_id' => (int) $row->id,
                'ledger_guid' => (string) $row->tally_guid,
                'name' => (string) $row->name,
                'mobile' => $row->mobile,
                'closing_balance_paise' => PaiseFormatter::fromDecimal((string) $row->closing_balance),
                'last_sale_date' => $row->last_sale_date,
                'days_inactive' => $daysInactive,
            ];
        }

        return $result;
    }

    /**
     * Identify slow-moving stock items with positive stock and zero sales within the inactivity window.
     *
     * @return array<int, array<string, mixed>>
     */
    public function inactiveItems(
        int $companyId,
        int $days = 30,
        ?string $asOfDate = null,
        int $limit = 50,
    ): array {
        $asOf = $asOfDate !== null ? Carbon::parse($asOfDate)->startOfDay() : Carbon::now('Asia/Kolkata')->startOfDay();

        $cutoff = $asOf->copy()->subDays(max(1, $days))->format('Y-m-d');

        $lastSoldSub = DB::table('tally_voucher_lines as tvl')
            ->join('tally_vouchers as tv', 'tv.id', '=', 'tvl.tally_voucher_id')
            ->select([
                'tvl.stock_item_guid',
                DB::raw('MAX(tv.voucher_date) as last_sold_date'),
            ])
            ->where('tv.tally_company_id', $companyId)
            ->where('tv.voucher_type_parent', 'sales')
            ->where('tv.is_cancelled', false)
            ->where('tv.is_optional', false)
            ->whereNull('tv.deleted_in_tally_at')
            ->whereNotNull('tvl.stock_item_guid')
            ->groupBy('tvl.stock_item_guid');

        $rows = DB::table('tally_stock_items as tsi')
            ->leftJoinSub($lastSoldSub, 'ls', static function ($join): void {
                $join->on('ls.stock_item_guid', '=', 'tsi.tally_guid');
            })
            ->select([
                'tsi.tally_guid',
                'tsi.name',
                'tsi.part_no',
                'tsi.stock_group_name',
                'tsi.closing_qty',
                'tsi.closing_value',
                'ls.last_sold_date',
            ])
            ->where('tsi.tally_company_id', $companyId)
            ->whereNull('tsi.deleted_in_tally_at')
            ->where('tsi.closing_qty', '>', 0)
            ->where(static function ($query) use ($cutoff): void {
                $query->whereNull('ls.last_sold_date')
                    ->orWhere('ls.last_sold_date', '<', $cutoff);
            })
            ->orderByDesc('tsi.closing_value')
            ->limit(max(1, min(200, $limit)))
            ->get();

        $result = [];

        foreach ($rows as $row) {
            $result[] = [
                'stock_item_guid' => (string) $row->tally_guid,
                'name' => (string) $row->name,
                'part_no' => $row->part_no,
                'stock_group_name' => $row->stock_group_name,
                'closing_qty' => (string) $row->closing_qty,
                'closing_value_paise' => PaiseFormatter::fromDecimal((string) $row->closing_value),
                'last_sold_date' => $row->last_sold_date,
            ];
        }

        return $result;
    }

    /**
     * Compile a complete Per-Party 360-degree profile including sales trend, ageing, vouchers, and notes.
     *
     * @return array<string, mixed>
     */
    public function partyProfile360(int $companyId, string $ledgerGuid, string $from, string $to): array
    {
        $ledger = $this->ledgerRepository
            ->getModel()
            ->newQuery()
            ->where('tally_company_id', $companyId)
            ->where('tally_guid', $ledgerGuid)
            ->first();

        if (! $ledger instanceof TallyLedger) {
            return [];
        }

        $periodExpr = db_grammar()->dateFormat('voucher_date', '%Y-%m');

        $monthlyTrendQuery = DB::table('tally_vouchers')
            ->select([
                DB::raw("{$periodExpr} as month_key"),
                'voucher_type_parent',
                DB::raw('COALESCE(SUM(total_amount), 0) as sum_total'),
            ])
            ->where('tally_company_id', $companyId)
            ->where('is_cancelled', false)
            ->where('is_optional', false)
            ->whereNull('deleted_in_tally_at')
            ->whereBetween('voucher_date', [$from, $to]);

        $this->applyLedgerIdentityMatch(
            $monthlyTrendQuery,
            'party_ledger_guid',
            'party_name',
            (string) $ledger->tally_guid,
            (string) $ledger->name
        );

        $monthlyTrend = $monthlyTrendQuery
            ->groupBy([DB::raw($periodExpr), 'voucher_type_parent'])
            ->orderBy('month_key')
            ->get()
            ->map(static fn ($row): array => [
                'month' => (string) $row->month_key,
                'voucher_type_parent' => (string) $row->voucher_type_parent,
                'amount_paise' => PaiseFormatter::fromDecimal((string) $row->sum_total),
            ])
            ->all();

        $billType = $ledger->primary_group === 'sundry_creditors' ? 'payable' : 'receivable';

        $ageing = $this->ageingService->computeAgeing($companyId, $billType, $to, null, $ledgerGuid);

        $notes = $this->partyNoteRepository
            ->getModel()
            ->newQuery()
            ->where('tally_company_id', $companyId)
            ->where('ledger_guid', $ledgerGuid)
            ->orderByDesc('created_at')
            ->limit(50)
            ->get()
            ->toArray();

        $recentVouchersQuery = DB::table('tally_vouchers')
            ->select([
                'id',
                'tally_guid',
                'voucher_type',
                'voucher_type_parent',
                'voucher_number',
                'voucher_date',
                'total_amount',
                'is_optional',
                'is_cancelled',
            ])
            ->where('tally_company_id', $companyId)
            ->whereNull('deleted_in_tally_at')
            ->whereBetween('voucher_date', [$from, $to]);

        $this->applyLedgerIdentityMatch(
            $recentVouchersQuery,
            'party_ledger_guid',
            'party_name',
            (string) $ledger->tally_guid,
            (string) $ledger->name
        );

        $recentVouchers = $recentVouchersQuery
            ->orderByDesc('voucher_date')
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->all();

        return [
            'ledger' => $ledger->toArray(),
            'monthly_trend' => $monthlyTrend,
            'ageing' => $ageing,
            'recent_vouchers' => $recentVouchers,
            'notes' => $notes,
        ];
    }

    /**
     * Compute Direct and Indirect Expenses breakdown from synced voucher ledger entries.
     *
     * @return array{direct_paise: int, indirect_paise: int, total_paise: int, items: array<int, array<string, mixed>>}
     */
    public function expensesBreakdown(int $companyId, string $from, string $to): array
    {
        $rows = DB::table('tally_voucher_ledger_entries as tvle')
            ->join('tally_vouchers as tv', 'tv.id', '=', 'tvle.tally_voucher_id')
            ->join('tally_ledgers as tl', static function ($join): void {
                $join->on('tl.tally_company_id', '=', 'tvle.tally_company_id')
                    ->on('tl.tally_guid', '=', 'tvle.ledger_guid');
            })
            ->select([
                'tl.tally_guid',
                'tl.name as ledger_name',
                'tl.parent_group',
                DB::raw('COALESCE(SUM(tvle.signed_amount), 0) as signed_total'),
            ])
            ->where('tv.tally_company_id', $companyId)
            ->where('tl.primary_group', 'expenses')
            ->where('tv.is_cancelled', false)
            ->where('tv.is_optional', false)
            ->whereNull('tv.deleted_in_tally_at')
            ->whereBetween('tv.voucher_date', [$from, $to])
            ->groupBy(['tl.tally_guid', 'tl.name', 'tl.parent_group'])
            ->get();

        $directPaise = 0;

        $indirectPaise = 0;

        $items = [];

        foreach ($rows as $row) {
            $expensePaise = -PaiseFormatter::fromDecimal((string) $row->signed_total);

            if ($expensePaise === 0) {
                continue;
            }

            $parentGroup = (string) ($row->parent_group ?? '');

            $isDirect = str_contains(strtolower($parentGroup), 'direct')
                && ! str_contains(strtolower($parentGroup), 'indirect');

            if ($isDirect) {
                $directPaise += $expensePaise;
            } else {
                $indirectPaise += $expensePaise;
            }

            $items[] = [
                'ledger_guid' => (string) $row->tally_guid,
                'ledger_name' => (string) $row->ledger_name,
                'parent_group' => $parentGroup,
                'classification' => $isDirect ? 'direct' : 'indirect',
                'amount_paise' => $expensePaise,
                'amount_decimal' => PaiseFormatter::toDecimal($expensePaise),
            ];
        }

        usort($items, static fn (array $a, array $b): int => $b['amount_paise'] <=> $a['amount_paise']);

        return [
            'direct_paise' => $directPaise,
            'indirect_paise' => $indirectPaise,
            'total_paise' => $directPaise + $indirectPaise,
            'items' => $items,
        ];
    }

    /**
     * Compute rule-based period-over-period variance and anomaly insights.
     *
     * @return array<int, array<string, mixed>>
     */
    public function varianceInsights(int $companyId, string $from, string $to): array
    {
        $fromDate = Carbon::parse($from)->startOfDay();

        $toDate = Carbon::parse($to)->startOfDay();

        $spanDays = max(1, (int) $fromDate->diffInDays($toDate) + 1);

        $prevTo = $fromDate->copy()->subDay()->format('Y-m-d');

        $prevFrom = $fromDate->copy()->subDays($spanDays)->format('Y-m-d');

        $current = $this->dashboardKpis($companyId, $from, $to);

        $previous = $this->dashboardKpis($companyId, $prevFrom, $prevTo);

        $insights = [];

        foreach (['sales', 'purchase', 'receipts', 'payments'] as $metric) {
            $curPaise = (int) $current[$metric]['amount_paise'];

            $prevPaise = (int) $previous[$metric]['amount_paise'];

            $deltaPaise = $curPaise - $prevPaise;

            $pctChange = $prevPaise > 0
                ? round(($deltaPaise / $prevPaise) * 100, 2)
                : ($curPaise > 0 ? 100.0 : 0.0);

            $insights[] = [
                'type' => 'period_variance',
                'metric' => $metric,
                'current_paise' => $curPaise,
                'previous_paise' => $prevPaise,
                'delta_paise' => $deltaPaise,
                'pct_change' => $pctChange,
                'direction' => $deltaPaise > 0 ? 'up' : ($deltaPaise < 0 ? 'down' : 'flat'),
            ];
        }

        $negativeStockCount = DB::table('tally_stock_items')
            ->where('tally_company_id', $companyId)
            ->whereNull('deleted_in_tally_at')
            ->where('closing_qty', '<', 0)
            ->count();

        if ($negativeStockCount > 0) {
            $insights[] = [
                'type' => 'negative_stock_alert',
                'count' => $negativeStockCount,
                'severity' => 'warning',
            ];
        }

        return $insights;
    }

    /**
     * Compile books-derived GSTR-1, GSTR-2, GSTR-3B tax liability, and HSN Summary reports.
     *
     * @return array<string, mixed>
     */
    public function gstSummary(int $companyId, string $from, string $to): array
    {
        $company = TallyCompany::query()->find($companyId);

        $outwardVouchers = DB::table('tally_vouchers')
            ->select([
                'id',
                'voucher_number',
                'voucher_date',
                'voucher_type_parent',
                'party_name',
                'party_gstin',
                'place_of_supply',
                'taxable_amount',
                'tax_amount',
                'total_amount',
            ])
            ->where('tally_company_id', $companyId)
            ->whereIn('voucher_type_parent', ['sales', 'credit_note'])
            ->where('is_cancelled', false)
            ->where('is_optional', false)
            ->whereNull('deleted_in_tally_at')
            ->whereBetween('voucher_date', [$from, $to])
            ->orderBy('voucher_date')
            ->orderBy('id')
            ->get();

        $inwardVouchers = DB::table('tally_vouchers')
            ->select([
                'id',
                'voucher_number',
                'voucher_date',
                'voucher_type_parent',
                'party_name',
                'party_gstin',
                'place_of_supply',
                'taxable_amount',
                'tax_amount',
                'total_amount',
            ])
            ->where('tally_company_id', $companyId)
            ->whereIn('voucher_type_parent', ['purchase', 'debit_note'])
            ->where('is_cancelled', false)
            ->where('is_optional', false)
            ->whereNull('deleted_in_tally_at')
            ->whereBetween('voucher_date', [$from, $to])
            ->orderBy('voucher_date')
            ->orderBy('id')
            ->get();

        $gstr1 = $this->aggregateGstSection($outwardVouchers, $company, 'credit_note');

        $gstr2 = $this->aggregateGstSection($inwardVouchers, $company, 'debit_note');

        $hsnRows = DB::table('tally_voucher_lines as tvl')
            ->join('tally_vouchers as tv', 'tv.id', '=', 'tvl.tally_voucher_id')
            ->select([
                DB::raw("COALESCE(tvl.hsn_code, 'UNCLASSIFIED') as hsn_code"),
                DB::raw("COALESCE(tvl.unit, 'NOS') as uqc"),
                'tvl.gst_rate',
                DB::raw('COALESCE(SUM(tvl.billed_qty), 0) as total_qty'),
                DB::raw('COALESCE(SUM(tvl.amount), 0) as taxable_value'),
            ])
            ->where('tv.tally_company_id', $companyId)
            ->whereIn('tv.voucher_type_parent', ['sales'])
            ->where('tv.is_cancelled', false)
            ->where('tv.is_optional', false)
            ->whereNull('tv.deleted_in_tally_at')
            ->whereBetween('tv.voucher_date', [$from, $to])
            ->groupBy([
                DB::raw("COALESCE(tvl.hsn_code, 'UNCLASSIFIED')"),
                DB::raw("COALESCE(tvl.unit, 'NOS')"),
                'tvl.gst_rate',
            ])
            ->orderBy('hsn_code')
            ->get();

        $hsnSummary = [];

        foreach ($hsnRows as $row) {
            $taxablePaise = PaiseFormatter::fromDecimal((string) $row->taxable_value);

            $rate = (float) $row->gst_rate;

            $taxPaise = (int) round($taxablePaise * ($rate / 100));

            $hsnSummary[] = [
                'hsn_code' => (string) $row->hsn_code,
                'uqc' => (string) $row->uqc,
                'gst_rate' => number_format($rate, 2, '.', ''),
                'total_qty' => number_format((float) $row->total_qty, 4, '.', ''),
                'taxable_paise' => $taxablePaise,
                'taxable_decimal' => PaiseFormatter::toDecimal($taxablePaise),
                'estimated_tax_paise' => $taxPaise,
                'estimated_tax_decimal' => PaiseFormatter::toDecimal($taxPaise),
            ];
        }

        $gstr3b = [
            'output_cgst_paise' => $gstr1['totals']['cgst_paise'],
            'output_sgst_paise' => $gstr1['totals']['sgst_paise'],
            'output_igst_paise' => $gstr1['totals']['igst_paise'],
            'input_cgst_paise' => $gstr2['totals']['cgst_paise'],
            'input_sgst_paise' => $gstr2['totals']['sgst_paise'],
            'input_igst_paise' => $gstr2['totals']['igst_paise'],
            'net_cgst_payable_paise' => $gstr1['totals']['cgst_paise'] - $gstr2['totals']['cgst_paise'],
            'net_sgst_payable_paise' => $gstr1['totals']['sgst_paise'] - $gstr2['totals']['sgst_paise'],
            'net_igst_payable_paise' => $gstr1['totals']['igst_paise'] - $gstr2['totals']['igst_paise'],
            'net_total_payable_paise' => $gstr1['totals']['tax_paise'] - $gstr2['totals']['tax_paise'],
        ];

        return [
            'period' => ['from' => $from, 'to' => $to],
            'gstr1' => $gstr1,
            'gstr2' => $gstr2,
            'gstr3b' => $gstr3b,
            'hsn_summary' => $hsnSummary,
        ];
    }

    /**
     * Export books-derived GSTR-1, GSTR-2, or HSN Summary data as CA-ready CSV.
     */
    public function exportGstCsv(int $companyId, string $from, string $to, string $section = 'gstr1'): string
    {
        $summary = $this->gstSummary($companyId, $from, $to);

        $handle = fopen('php://temp', 'r+');

        if ($handle === false) {
            return '';
        }

        if ($section === 'hsn') {
            fputcsv($handle, ['HSN Code', 'UQC', 'GST Rate %', 'Total Qty', 'Taxable Value', 'Estimated Tax']);

            foreach ($summary['hsn_summary'] as $row) {
                fputcsv($handle, [
                    $row['hsn_code'],
                    $row['uqc'],
                    $row['gst_rate'],
                    $row['total_qty'],
                    $row['taxable_decimal'],
                    $row['estimated_tax_decimal'],
                ]);
            }
        } else {
            $bucket = $section === 'gstr2' ? $summary['gstr2'] : $summary['gstr1'];

            fputcsv($handle, ['Bucket', 'Voucher No', 'Date', 'Party Name', 'GSTIN', 'Taxable', 'CGST', 'SGST', 'IGST', 'Invoice Total']);

            foreach (['b2b', 'b2c'] as $group) {
                foreach ($bucket[$group] as $entry) {
                    fputcsv($handle, [
                        strtoupper($group),
                        $entry['voucher_number'],
                        $entry['voucher_date'],
                        $entry['party_name'],
                        $entry['party_gstin'] ?? 'URP',
                        PaiseFormatter::toDecimal($entry['taxable_paise']),
                        PaiseFormatter::toDecimal($entry['cgst_paise']),
                        PaiseFormatter::toDecimal($entry['sgst_paise']),
                        PaiseFormatter::toDecimal($entry['igst_paise']),
                        PaiseFormatter::toDecimal($entry['total_paise']),
                    ]);
                }
            }
        }

        rewind($handle);

        $csv = (string) stream_get_contents($handle);

        fclose($handle);

        return $csv;
    }

    /**
     * Export the complete books-derived GSTR-1, GSTR-2, GSTR-3B, and HSN Summary as CA-ready JSON.
     */
    public function exportGstJson(int $companyId, string $from, string $to): string
    {
        return (string) json_encode(
            $this->gstSummary($companyId, $from, $to),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
    }

    /**
     * Aggregate top parties for sales or purchase voucher types under strict ONLY_FULL_GROUP_BY.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function topPartiesByVoucherType(
        int $companyId,
        string $voucherTypeParent,
        string $from,
        string $to,
        int $limit,
    ): array {
        $rows = DB::table('tally_vouchers')
            ->select([
                'party_ledger_guid',
                'party_name',
                DB::raw('COUNT(*) as voucher_count'),
                DB::raw('COALESCE(SUM(total_amount), 0) as sum_total'),
            ])
            ->where('tally_company_id', $companyId)
            ->where('voucher_type_parent', $voucherTypeParent)
            ->where('is_cancelled', false)
            ->where('is_optional', false)
            ->whereNull('deleted_in_tally_at')
            ->whereNotNull('party_name')
            ->whereBetween('voucher_date', [$from, $to])
            ->groupBy(['party_ledger_guid', 'party_name'])
            ->orderByDesc('sum_total')
            ->limit(max(1, min(100, $limit)))
            ->get();

        $guids = $rows->pluck('party_ledger_guid')->filter()->unique()->values()->all();

        $ledgerIdsByGuid = $guids !== []
            ? DB::table('tally_ledgers')
                ->where('tally_company_id', $companyId)
                ->whereIn('tally_guid', $guids)
                ->pluck('id', 'tally_guid')
            : collect();

        $unresolvedNames = [];

        foreach ($rows as $row) {
            $hasGuidMatch = $row->party_ledger_guid !== null
                && $ledgerIdsByGuid->get($row->party_ledger_guid) !== null;

            $lowerName = mb_strtolower(trim((string) $row->party_name));

            if (
                ! $hasGuidMatch
                && $lowerName !== ''
            ) {
                $unresolvedNames[] = $lowerName;
            }
        }

        $unresolvedNames = array_values(array_unique($unresolvedNames));

        $fallbackLedgersByLowerName = [];

        if ($unresolvedNames !== []) {
            $placeholders = implode(', ', array_fill(0, count($unresolvedNames), '?'));

            $fallbackRows = DB::table('tally_ledgers')
                ->select(['id', 'tally_guid', 'name'])
                ->where('tally_company_id', $companyId)
                ->whereNull('deleted_in_tally_at')
                ->whereRaw("LOWER(name) IN ({$placeholders})", $unresolvedNames)
                ->get();

            foreach ($fallbackRows as $fallbackRow) {
                $fallbackLedgersByLowerName[mb_strtolower(trim((string) $fallbackRow->name))] = [
                    'id' => (int) $fallbackRow->id,
                    'guid' => (string) $fallbackRow->tally_guid,
                ];
            }
        }

        $result = [];

        foreach ($rows as $row) {
            $paise = PaiseFormatter::fromDecimal((string) $row->sum_total);

            $ledgerId = $row->party_ledger_guid !== null
                ? ($ledgerIdsByGuid->get($row->party_ledger_guid) !== null ? (int) $ledgerIdsByGuid->get($row->party_ledger_guid) : null)
                : null;

            $partyLedgerGuid = $row->party_ledger_guid;

            if ($ledgerId === null) {
                $fallback = $fallbackLedgersByLowerName[mb_strtolower(trim((string) $row->party_name))] ?? null;

                if ($fallback !== null) {
                    $ledgerId = $fallback['id'];

                    $partyLedgerGuid = $partyLedgerGuid ?? $fallback['guid'];
                }
            }

            $result[] = [
                'ledger_id' => $ledgerId,
                'party_ledger_guid' => $partyLedgerGuid,
                'party_name' => (string) $row->party_name,
                'voucher_count' => (int) $row->voucher_count,
                'total_amount_paise' => $paise,
                'total_amount_decimal' => PaiseFormatter::toDecimal($paise),
            ];
        }

        return $result;
    }

    /**
     * Scope a query to rows matching a ledger GUID or null-GUID case-insensitive ledger name fallback.
     */
    protected function applyLedgerIdentityMatch(
        Builder $query,
        string $guidColumn,
        string $nameColumn,
        string $ledgerGuid,
        string $ledgerName,
    ): void {
        $trimmedName = trim($ledgerName);

        $query->where(static function (Builder $nested) use ($guidColumn, $nameColumn, $ledgerGuid, $trimmedName): void {
            $nested->where($guidColumn, $ledgerGuid);

            if ($trimmedName !== '') {
                $nested->orWhere(static function (Builder $fallback) use ($guidColumn, $nameColumn, $trimmedName): void {
                    $fallback->whereNull($guidColumn)
                        ->whereRaw("LOWER({$nameColumn}) = LOWER(?)", [$trimmedName]);
                });
            }
        });
    }

    /**
     * Split GST vouchers into B2B and B2C buckets and compute CGST, SGST, and IGST splits.
     *
     * @param  iterable<int, object>  $vouchers
     * @return array<string, mixed>
     */
    protected function aggregateGstSection(iterable $vouchers, ?TallyCompany $company, string $contraType): array
    {
        $b2b = [];

        $b2c = [];

        $totals = [
            'taxable_paise' => 0,
            'tax_paise' => 0,
            'cgst_paise' => 0,
            'sgst_paise' => 0,
            'igst_paise' => 0,
            'total_paise' => 0,
        ];

        foreach ($vouchers as $voucher) {
            $sign = $voucher->voucher_type_parent === $contraType ? -1 : 1;

            $taxablePaise = $sign * PaiseFormatter::fromDecimal((string) $voucher->taxable_amount);

            $taxPaise = $sign * PaiseFormatter::fromDecimal((string) $voucher->tax_amount);

            $totalPaise = $sign * PaiseFormatter::fromDecimal((string) $voucher->total_amount);

            $isInterState = GstValidator::isInterState(
                $company?->gstin,
                $company?->state_name,
                $voucher->party_gstin,
                $voucher->place_of_supply
            ) ?? false;

            if ($isInterState) {
                $igstPaise = $taxPaise;
                $cgstPaise = 0;
                $sgstPaise = 0;
            } else {
                $cgstPaise = intdiv($taxPaise, 2);
                $sgstPaise = $taxPaise - $cgstPaise;
                $igstPaise = 0;
            }

            $entry = [
                'voucher_id' => (int) $voucher->id,
                'voucher_number' => (string) ($voucher->voucher_number ?? ''),
                'voucher_date' => (string) $voucher->voucher_date,
                'voucher_type_parent' => (string) $voucher->voucher_type_parent,
                'party_name' => (string) ($voucher->party_name ?? ''),
                'party_gstin' => $voucher->party_gstin,
                'taxable_paise' => $taxablePaise,
                'cgst_paise' => $cgstPaise,
                'sgst_paise' => $sgstPaise,
                'igst_paise' => $igstPaise,
                'total_paise' => $totalPaise,
            ];

            $isB2b = is_string($voucher->party_gstin)
                && trim($voucher->party_gstin) !== ''
                && strtoupper(trim($voucher->party_gstin)) !== 'URP';

            if ($isB2b) {
                $b2b[] = $entry;
            } else {
                $b2c[] = $entry;
            }

            $totals['taxable_paise'] += $taxablePaise;
            $totals['tax_paise'] += $taxPaise;
            $totals['cgst_paise'] += $cgstPaise;
            $totals['sgst_paise'] += $sgstPaise;
            $totals['igst_paise'] += $igstPaise;
            $totals['total_paise'] += $totalPaise;
        }

        return [
            'b2b' => $b2b,
            'b2c' => $b2c,
            'totals' => $totals,
        ];
    }
}
