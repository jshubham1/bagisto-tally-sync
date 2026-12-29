<?php

namespace OpenTally\BagistoTallySync\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use OpenTally\BagistoTallySync\Support\PaiseFormatter;

class AgeingService
{
    /**
     * Default overdue ageing day slabs matching Livekeeping standards.
     *
     * @var array<int, array{key: string, min: int, max: int|null}>
     */
    public const DEFAULT_SLABS = [
        ['key' => '0_30', 'min' => 0, 'max' => 30],
        ['key' => '31_60', 'min' => 31, 'max' => 60],
        ['key' => '61_90', 'min' => 61, 'max' => 90],
        ['key' => '91_120', 'min' => 91, 'max' => 120],
        ['key' => '120_plus', 'min' => 121, 'max' => null],
    ];

    /**
     * Format an ageing bucket or slab key into a clean column heading such as Not Due or 120+d.
     */
    public static function formatSlabLabel(string $slabKey): string
    {
        $normalized = trim($slabKey);

        if ($normalized === 'not_due') {
            if (
                function_exists('app')
                && app()->bound('translator')
            ) {
                return tally_t('tally_sync::app.parties.ageing-not-due');
            }

            return 'Not Due';
        }

        if (preg_match('/^(\d+)_plus$/', $normalized, $matches) === 1) {
            return $matches[1].'+d';
        }

        if (preg_match('/^(\d+)_(\d+)$/', $normalized, $matches) === 1) {
            return $matches[1].'-'.$matches[2].'d';
        }

        return str_replace('_', '-', $normalized).'d';
    }

    /**
     * Compute customizable-slab Receivables or Payables ageing with exact On Account residuals.
     *
     * @param  array<int, array{key: string, min: int, max: int|null}>|null  $customSlabs
     * @param  array<int, string>|null  $allowedLedgerGroups
     * @return array<string, mixed>
     */
    public function computeAgeing(
        int $companyId,
        string $billType = 'receivable',
        ?string $asOfDate = null,
        ?array $customSlabs = null,
        ?string $ledgerGuid = null,
        ?array $allowedLedgerGroups = null,
    ): array {
        $asOf = $asOfDate !== null
            ? Carbon::parse($asOfDate)->startOfDay()
            : Carbon::now('Asia/Kolkata')->startOfDay();

        $slabs = $this->normalizeSlabs($customSlabs ?? self::DEFAULT_SLABS);

        $lowerAllowedGroups = $allowedLedgerGroups !== null && $allowedLedgerGroups !== []
            ? array_values(array_unique(array_map(static fn (string $g): string => strtolower(trim($g)), $allowedLedgerGroups)))
            : null;

        $billsQuery = DB::table('tally_outstanding_bills')
            ->where('tally_company_id', $companyId)
            ->where('bill_type', $billType)
            ->orderBy('party_name')
            ->orderBy('due_date');

        if ($ledgerGuid !== null) {
            $billsQuery->where('ledger_guid', $ledgerGuid);
        }

        $primaryGroup = $billType === 'payable' ? 'sundry_creditors' : 'sundry_debtors';

        $ledgersQuery = DB::table('tally_ledgers')
            ->select(['tally_guid', 'name', 'parent_group', 'primary_group', 'mobile', 'email', 'closing_balance', 'credit_days'])
            ->where('tally_company_id', $companyId)
            ->whereNull('deleted_in_tally_at');

        if ($ledgerGuid !== null) {
            $ledgersQuery->where('tally_guid', $ledgerGuid);
        } else {
            $ledgersQuery->where('primary_group', $primaryGroup);
        }

        if ($lowerAllowedGroups !== null) {
            $ledgersQuery->where(static function ($query) use ($lowerAllowedGroups): void {
                $placeholders = implode(', ', array_fill(0, count($lowerAllowedGroups), '?'));

                $query->whereRaw("LOWER(COALESCE(parent_group, '')) IN ({$placeholders})", $lowerAllowedGroups)
                    ->orWhereRaw("LOWER(COALESCE(primary_group, '')) IN ({$placeholders})", $lowerAllowedGroups);
            });
        }

        $ledgers = $ledgersQuery->get()->keyBy('tally_guid');

        if ($lowerAllowedGroups !== null) {
            $allowedGuids = $ledgers->keys()->all();

            if ($allowedGuids === []) {
                $billsQuery->whereRaw('1 = 0');
            } else {
                $billsQuery->whereIn('ledger_guid', $allowedGuids);
            }
        }

        $bills = $billsQuery->get();

        $partyRows = [];

        foreach ($ledgers as $guid => $ledger) {
            $partyRows[(string) $guid] = $this->emptyPartyBucket(
                (string) $guid,
                (string) $ledger->name,
                $ledger->parent_group,
                $ledger->mobile,
                $ledger->email,
                PaiseFormatter::fromDecimal((string) $ledger->closing_balance),
                $slabs
            );
        }

        foreach ($bills as $bill) {
            $guid = (string) $bill->ledger_guid;

            if (! isset($partyRows[$guid])) {
                $partyRows[$guid] = $this->emptyPartyBucket(
                    $guid,
                    (string) $bill->party_name,
                    $bill->party_group,
                    null,
                    null,
                    0,
                    $slabs
                );
            }

            $pendingPaise = PaiseFormatter::fromDecimal((string) $bill->pending_amount);

            $partyRows[$guid]['bills_pending_paise'] += $pendingPaise;

            $referenceDateStr = $bill->due_date ?? $bill->bill_date;

            $overdueDays = 0;

            $isNotDue = false;

            if ($referenceDateStr !== null) {
                $refDate = Carbon::parse((string) $referenceDateStr)->startOfDay();

                if ($refDate->gt($asOf)) {
                    $isNotDue = true;
                } else {
                    $overdueDays = (int) $refDate->diffInDays($asOf);
                }
            }

            $bucketKey = $isNotDue ? 'not_due' : $this->matchSlabKey($overdueDays, $slabs);

            $partyRows[$guid]['buckets'][$bucketKey] += $pendingPaise;

            $partyRows[$guid]['bills'][] = [
                'bill_key_hash' => (string) $bill->bill_key_hash,
                'bill_name' => (string) $bill->bill_name,
                'bill_date' => $bill->bill_date,
                'due_date' => $bill->due_date,
                'overdue_days' => $isNotDue ? 0 : $overdueDays,
                'bucket' => $bucketKey,
                'pending_amount_paise' => $pendingPaise,
                'pending_amount_decimal' => PaiseFormatter::toDecimal($pendingPaise),
            ];
        }

        $grandTotals = [
            'closing_balance_paise' => 0,
            'bills_pending_paise' => 0,
            'on_account_paise' => 0,
            'buckets' => $this->emptyBucketTotals($slabs),
        ];

        $parties = [];

        foreach ($partyRows as $row) {
            $onAccountPaise = $row['closing_balance_paise'] - $row['bills_pending_paise'];

            if (
                $row['closing_balance_paise'] === 0
                && $row['bills_pending_paise'] === 0
                && $row['bills'] === []
            ) {
                continue;
            }

            $row['on_account_paise'] = $onAccountPaise;
            $row['on_account_decimal'] = PaiseFormatter::toDecimal($onAccountPaise);
            $row['closing_balance_decimal'] = PaiseFormatter::toDecimal($row['closing_balance_paise']);
            $row['bills_pending_decimal'] = PaiseFormatter::toDecimal($row['bills_pending_paise']);

            $grandTotals['closing_balance_paise'] += $row['closing_balance_paise'];
            $grandTotals['bills_pending_paise'] += $row['bills_pending_paise'];
            $grandTotals['on_account_paise'] += $onAccountPaise;

            foreach ($row['buckets'] as $key => $amountPaise) {
                $grandTotals['buckets'][$key] += $amountPaise;
            }

            $parties[] = $row;
        }

        usort(
            $parties,
            static fn (array $a, array $b): int => abs($b['closing_balance_paise']) <=> abs($a['closing_balance_paise'])
        );

        return [
            'bill_type' => $billType,
            'as_of_date' => $asOf->format('Y-m-d'),
            'slabs' => $slabs,
            'totals' => $grandTotals,
            'parties' => $parties,
        ];
    }

    /**
     * Normalize custom ageing slab definitions into ordered non-overlapping ranges.
     *
     * @param  array<int, array{key?: string, min: int, max: int|null}>  $slabs
     * @return array<int, array{key: string, min: int, max: int|null}>
     */
    protected function normalizeSlabs(array $slabs): array
    {
        if ($slabs === []) {
            return self::DEFAULT_SLABS;
        }

        $normalized = [];

        foreach ($slabs as $slab) {
            $min = max(0, (int) ($slab['min'] ?? 0));

            $max = array_key_exists('max', $slab)
                && $slab['max'] !== null
                ? max($min, (int) $slab['max'])
                : null;

            $key = isset($slab['key'])
                && trim((string) $slab['key']) !== ''
                ? trim((string) $slab['key'])
                : ($max === null ? "{$min}_plus" : "{$min}_{$max}");

            $normalized[] = [
                'key' => $key,
                'min' => $min,
                'max' => $max,
            ];
        }

        usort($normalized, static fn (array $a, array $b): int => $a['min'] <=> $b['min']);

        return $normalized;
    }

    /**
     * Resolve the ageing slab key for a given non-negative overdue day count.
     *
     * @param  array<int, array{key: string, min: int, max: int|null}>  $slabs
     */
    protected function matchSlabKey(int $overdueDays, array $slabs): string
    {
        foreach ($slabs as $slab) {
            if (
                $overdueDays >= $slab['min']
                && (
                    $slab['max'] === null
                    || $overdueDays <= $slab['max']
                )
            ) {
                return $slab['key'];
            }
        }

        $last = end($slabs);

        return is_array($last) ? $last['key'] : '120_plus';
    }

    /**
     * Initialize an empty per-party ageing accumulator structure.
     *
     * @param  array<int, array{key: string, min: int, max: int|null}>  $slabs
     * @return array<string, mixed>
     */
    protected function emptyPartyBucket(
        string $ledgerGuid,
        string $partyName,
        ?string $partyGroup,
        ?string $mobile,
        ?string $email,
        int $closingBalancePaise,
        array $slabs,
    ): array {
        return [
            'ledger_guid' => $ledgerGuid,
            'party_name' => $partyName,
            'party_group' => $partyGroup,
            'mobile' => $mobile,
            'email' => $email,
            'closing_balance_paise' => $closingBalancePaise,
            'bills_pending_paise' => 0,
            'on_account_paise' => 0,
            'buckets' => $this->emptyBucketTotals($slabs),
            'bills' => [],
        ];
    }

    /**
     * Initialize zero-filled integer paise totals for not_due and every configured overdue slab.
     *
     * @param  array<int, array{key: string, min: int, max: int|null}>  $slabs
     * @return array<string, int>
     */
    protected function emptyBucketTotals(array $slabs): array
    {
        $totals = ['not_due' => 0];

        foreach ($slabs as $slab) {
            $totals[$slab['key']] = 0;
        }

        return $totals;
    }
}
