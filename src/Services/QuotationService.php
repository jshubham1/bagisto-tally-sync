<?php

namespace OpenTally\BagistoTallySync\Services;

use Illuminate\Support\Facades\DB;
use OpenTally\BagistoTallySync\Exceptions\OutboxValidationException;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Models\TallyOutboxJob;
use OpenTally\BagistoTallySync\Models\TallyQuotation;
use OpenTally\BagistoTallySync\Repositories\TallyQuotationRepository;
use OpenTally\BagistoTallySync\Support\GstValidator;
use OpenTally\BagistoTallySync\Support\InputNormalizer;
use OpenTally\BagistoTallySync\Support\PaiseFormatter;

class QuotationService
{
    /**
     * Create a new service instance.
     */
    public function __construct(
        protected TallyQuotationRepository $quotationRepository,
        protected OutboxWriteService $outboxWriteService,
    ) {}

    /**
     * Create a non-accounting quotation with exact integer-paise line totals.
     *
     * @param  array<string, mixed>  $data
     */
    public function create(TallyCompany $company, array $data, ?int $createdByAdminId = null): TallyQuotation
    {
        $partyGstin = InputNormalizer::nullableString($data['party_gstin'] ?? null, 20);

        if (
            $partyGstin !== null
            && strtoupper($partyGstin) !== 'URP'
            && ! GstValidator::isValidGstin($partyGstin)
        ) {
            throw new OutboxValidationException(
                'invalid_gstin',
                'Party GSTIN failed 15-character Mod-36 checksum validation.',
                422
            );
        }

        $quoteDate = InputNormalizer::nullableDate($data['quote_date'] ?? null) ?? now()->format('Y-m-d');

        $computed = $this->normalizeAndComputeItems(is_array($data['items'] ?? null) ? $data['items'] : []);

        $explicitQuoteNumber = InputNormalizer::nullableString($data['quote_number'] ?? null, 64);

        return DB::transaction(function () use (
            $company,
            $data,
            $partyGstin,
            $quoteDate,
            $computed,
            $explicitQuoteNumber,
            $createdByAdminId
        ): TallyQuotation {
            $quoteNumber = $explicitQuoteNumber
                ?? $this->generateNextQuoteNumber((int) $company->id, $quoteDate);

            return $this->quotationRepository->create([
                'tally_company_id' => (int) $company->id,
                'quote_number' => $quoteNumber,
                'quote_date' => $quoteDate,
                'valid_until' => InputNormalizer::nullableDate($data['valid_until'] ?? null),
                'party_ledger_guid' => InputNormalizer::nullableString($data['party_ledger_guid'] ?? null, 64),
                'party_name' => mb_substr(trim((string) ($data['party_name'] ?? '')), 0, 255),
                'party_mobile' => InputNormalizer::nullableString($data['party_mobile'] ?? null, 32),
                'party_gstin' => $partyGstin,
                'status' => 'draft',
                'taxable_amount' => PaiseFormatter::toDecimal($computed['taxable_paise']),
                'tax_amount' => PaiseFormatter::toDecimal($computed['tax_paise']),
                'total_amount' => PaiseFormatter::toDecimal($computed['total_paise']),
                'items_json' => $computed['items'],
                'terms_text' => InputNormalizer::nullableString($data['terms_text'] ?? null),
                'created_by_admin_id' => $createdByAdminId,
            ]);
        });
    }

    /**
     * Update an unconverted quotation and recompute exact line and tax totals.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(TallyQuotation $quotation, array $data): TallyQuotation
    {
        if (in_array($quotation->status, ['converted_so', 'converted_inv', 'cancelled'], true)) {
            throw new OutboxValidationException(
                'quotation_immutable',
                'Converted or cancelled quotations cannot be modified.',
                422
            );
        }

        $update = [];

        if (array_key_exists('party_gstin', $data)) {
            $gstin = InputNormalizer::nullableString($data['party_gstin'], 20);

            if (
                $gstin !== null
                && strtoupper($gstin) !== 'URP'
                && ! GstValidator::isValidGstin($gstin)
            ) {
                throw new OutboxValidationException(
                    'invalid_gstin',
                    'Party GSTIN failed 15-character Mod-36 checksum validation.',
                    422
                );
            }

            $update['party_gstin'] = $gstin;
        }

        if (array_key_exists('quote_date', $data)) {
            $update['quote_date'] = InputNormalizer::nullableDate($data['quote_date']) ?? $quotation->quote_date?->format('Y-m-d');
        }

        if (array_key_exists('valid_until', $data)) {
            $update['valid_until'] = InputNormalizer::nullableDate($data['valid_until']);
        }

        if (array_key_exists('party_ledger_guid', $data)) {
            $update['party_ledger_guid'] = InputNormalizer::nullableString($data['party_ledger_guid'], 64);
        }

        if (array_key_exists('party_name', $data)) {
            $update['party_name'] = mb_substr(trim((string) $data['party_name']), 0, 255);
        }

        if (array_key_exists('party_mobile', $data)) {
            $update['party_mobile'] = InputNormalizer::nullableString($data['party_mobile'], 32);
        }

        if (array_key_exists('terms_text', $data)) {
            $update['terms_text'] = InputNormalizer::nullableString($data['terms_text']);
        }

        if (
            array_key_exists('items', $data)
            && is_array($data['items'])
        ) {
            $computed = $this->normalizeAndComputeItems($data['items']);

            $update['items_json'] = $computed['items'];
            $update['taxable_amount'] = PaiseFormatter::toDecimal($computed['taxable_paise']);
            $update['tax_amount'] = PaiseFormatter::toDecimal($computed['tax_paise']);
            $update['total_amount'] = PaiseFormatter::toDecimal($computed['total_paise']);
        }

        $updated = $this->quotationRepository->update($update, $quotation->id);

        return $updated;
    }

    /**
     * Mark a quotation as shared with the customer.
     */
    public function markSent(TallyQuotation $quotation): TallyQuotation
    {
        $nextStatus = $quotation->status === 'draft' ? 'sent' : $quotation->status;

        $updated = $this->quotationRepository->update([
            'status' => $nextStatus,
            'shared_at' => now(),
        ], $quotation->id);

        return $updated;
    }

    /**
     * Cancel an unconverted quotation.
     */
    public function cancel(TallyQuotation $quotation): TallyQuotation
    {
        if (in_array($quotation->status, ['converted_so', 'converted_inv'], true)) {
            throw new OutboxValidationException(
                'quotation_already_converted',
                'Converted quotations cannot be cancelled.',
                422
            );
        }

        $updated = $this->quotationRepository->update([
            'status' => 'cancelled',
        ], $quotation->id);

        return $updated;
    }

    /**
     * Convert a quotation in one click into a validated Tally Sales Order outbox job.
     *
     * @param  array<string, mixed>  $conversionOptions
     */
    public function convertToSalesOrder(
        TallyQuotation $quotation,
        array $conversionOptions = [],
        ?int $adminId = null,
    ): TallyOutboxJob {
        return $this->convert($quotation, 'sales_order', 'converted_so', $conversionOptions, $adminId);
    }

    /**
     * Convert a quotation in one click into a validated Tally Sales Invoice outbox job.
     *
     * @param  array<string, mixed>  $conversionOptions
     */
    public function convertToSalesInvoice(
        TallyQuotation $quotation,
        array $conversionOptions = [],
        ?int $adminId = null,
    ): TallyOutboxJob {
        return $this->convert($quotation, 'sales', 'converted_inv', $conversionOptions, $adminId);
    }

    /**
     * Execute atomic quotation conversion into a validated Tally outbox voucher job.
     *
     * @param  array<string, mixed>  $conversionOptions
     */
    protected function convert(
        TallyQuotation $quotation,
        string $targetEntityType,
        string $targetStatus,
        array $conversionOptions,
        ?int $adminId,
    ): TallyOutboxJob {
        if (in_array($quotation->status, ['converted_so', 'converted_inv', 'cancelled'], true)) {
            throw new OutboxValidationException(
                'quotation_already_converted',
                'Quotation has already been converted or cancelled.',
                422
            );
        }

        $company = $quotation->company;

        return DB::transaction(function () use ($quotation, $company, $targetEntityType, $targetStatus, $conversionOptions, $adminId): TallyOutboxJob {
            $taxablePaise = PaiseFormatter::fromDecimal((string) $quotation->taxable_amount);

            $taxPaise = PaiseFormatter::fromDecimal((string) $quotation->tax_amount);

            $totalPaise = PaiseFormatter::fromDecimal((string) $quotation->total_amount);

            $placeOfSupply = InputNormalizer::nullableString($conversionOptions['place_of_supply'] ?? null, 80)
                ?? $company->state_name;

            $isInterState = GstValidator::isInterState(
                $company->gstin,
                $company->state_name,
                $quotation->party_gstin,
                $placeOfSupply
            ) ?? false;

            $salesLedgerName = InputNormalizer::nullableString($conversionOptions['sales_ledger_name'] ?? null, 255)
                ?? 'Sales Accounts';

            $ledgerEntries = [
                [
                    'ledger_guid' => $quotation->party_ledger_guid,
                    'ledger_name' => $quotation->party_name,
                    'is_party_ledger' => true,
                    'is_debit' => true,
                    'signed_amount_paise' => -$totalPaise,
                ],
                [
                    'ledger_guid' => InputNormalizer::nullableString($conversionOptions['sales_ledger_guid'] ?? null, 64),
                    'ledger_name' => $salesLedgerName,
                    'is_party_ledger' => false,
                    'is_debit' => false,
                    'signed_amount_paise' => $taxablePaise,
                ],
            ];

            if ($taxPaise > 0) {
                if ($isInterState) {
                    $ledgerEntries[] = [
                        'ledger_guid' => InputNormalizer::nullableString($conversionOptions['igst_ledger_guid'] ?? null, 64),
                        'ledger_name' => InputNormalizer::nullableString($conversionOptions['igst_ledger_name'] ?? null, 255) ?? 'Output IGST',
                        'is_party_ledger' => false,
                        'is_debit' => false,
                        'tax_type' => 'igst',
                        'signed_amount_paise' => $taxPaise,
                    ];
                } else {
                    $cgstPaise = intdiv($taxPaise, 2);

                    $sgstPaise = $taxPaise - $cgstPaise;

                    $ledgerEntries[] = [
                        'ledger_guid' => InputNormalizer::nullableString($conversionOptions['cgst_ledger_guid'] ?? null, 64),
                        'ledger_name' => InputNormalizer::nullableString($conversionOptions['cgst_ledger_name'] ?? null, 255) ?? 'Output CGST',
                        'is_party_ledger' => false,
                        'is_debit' => false,
                        'tax_type' => 'cgst',
                        'signed_amount_paise' => $cgstPaise,
                    ];

                    $ledgerEntries[] = [
                        'ledger_guid' => InputNormalizer::nullableString($conversionOptions['sgst_ledger_guid'] ?? null, 64),
                        'ledger_name' => InputNormalizer::nullableString($conversionOptions['sgst_ledger_name'] ?? null, 255) ?? 'Output SGST',
                        'is_party_ledger' => false,
                        'is_debit' => false,
                        'tax_type' => 'sgst',
                        'signed_amount_paise' => $sgstPaise,
                    ];
                }
            }

            $voucherDate = InputNormalizer::nullableDate($conversionOptions['voucher_date'] ?? null)
                ?? $quotation->quote_date?->format('Y-m-d')
                ?? now()->format('Y-m-d');

            $payload = [
                'voucher_type' => $targetEntityType === 'sales_order' ? 'Sales Order' : 'Sales',
                'voucher_date' => $voucherDate,
                'reference_no' => $quotation->quote_number,
                'party_ledger_guid' => $quotation->party_ledger_guid,
                'party_name' => $quotation->party_name,
                'party_gstin' => $quotation->party_gstin,
                'place_of_supply' => $placeOfSupply,
                'taxable_amount_paise' => $taxablePaise,
                'tax_amount_paise' => $taxPaise,
                'total_amount_paise' => $totalPaise,
                'lines' => is_array($quotation->items_json) ? $quotation->items_json : [],
                'ledger_entries' => $ledgerEntries,
                'narration' => InputNormalizer::nullableString($conversionOptions['narration'] ?? null)
                    ?? "Converted from Quotation {$quotation->quote_number}",
            ];

            if (array_key_exists('posting_mode', $conversionOptions)) {
                $payload['posting_mode'] = $conversionOptions['posting_mode'];
            }

            $job = $this->outboxWriteService->enqueue(
                $company,
                $targetEntityType,
                $payload,
                $adminId ?? $quotation->created_by_admin_id,
                sprintf('quote-conv-%d-%s', $quotation->id, $targetEntityType),
                'tally_quotation',
                (int) $quotation->id,
            );

            $this->quotationRepository->update([
                'status' => $targetStatus,
                'converted_outbox_job_id' => (int) $job->id,
            ], $quotation->id);

            return $job;
        });
    }

    /**
     * Normalize quotation item rows and compute taxable, tax, and grand totals in integer paise.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array{items: array<int, array<string, mixed>>, taxable_paise: int, tax_paise: int, total_paise: int}
     */
    protected function normalizeAndComputeItems(array $items): array
    {
        if ($items === []) {
            throw new OutboxValidationException(
                'quotation_items_required',
                'At least one quotation line item is required.',
                422
            );
        }

        $normalized = [];

        $taxableTotal = 0;

        $taxTotal = 0;

        foreach ($items as $item) {
            $qty = max(0.0, (float) ($item['qty'] ?? $item['billed_qty'] ?? 0));

            $ratePaise = array_key_exists('rate_paise', $item)
                ? (int) $item['rate_paise']
                : PaiseFormatter::fromDecimal((string) ($item['rate'] ?? '0'));

            $discountPct = max(0.0, min(100.0, (float) ($item['discount_pct'] ?? 0)));

            $gstRate = max(0.0, min(100.0, (float) ($item['gst_rate'] ?? 0)));

            $grossPaise = (int) round($qty * $ratePaise);

            $discountPaise = (int) round($grossPaise * ($discountPct / 100));

            $lineTaxablePaise = max(0, $grossPaise - $discountPaise);

            $lineTaxPaise = (int) round($lineTaxablePaise * ($gstRate / 100));

            $taxableTotal += $lineTaxablePaise;

            $taxTotal += $lineTaxPaise;

            $normalized[] = [
                'stock_item_guid' => InputNormalizer::nullableString($item['stock_item_guid'] ?? null, 64),
                'stock_item_name' => mb_substr(trim((string) ($item['stock_item_name'] ?? $item['name'] ?? '')), 0, 255),
                'hsn_code' => InputNormalizer::nullableString($item['hsn_code'] ?? null, 20),
                'unit' => InputNormalizer::nullableString($item['unit'] ?? null, 40) ?? 'NOS',
                'qty' => round($qty, 4),
                'rate' => PaiseFormatter::toDecimal($ratePaise),
                'rate_paise' => $ratePaise,
                'discount_pct' => round($discountPct, 2),
                'gst_rate' => round($gstRate, 2),
                'amount_paise' => $lineTaxablePaise,
                'taxable_paise' => $lineTaxablePaise,
                'tax_paise' => $lineTaxPaise,
                'line_total_paise' => $lineTaxablePaise + $lineTaxPaise,
            ];
        }

        return [
            'items' => $normalized,
            'taxable_paise' => $taxableTotal,
            'tax_paise' => $taxTotal,
            'total_paise' => $taxableTotal + $taxTotal,
        ];
    }

    /**
     * Generate a concurrency-safe sequential monthly quotation number scoped to the company.
     */
    protected function generateNextQuoteNumber(int $companyId, string $quoteDate): string
    {
        DB::table('tally_companies')
            ->where('id', $companyId)
            ->lockForUpdate()
            ->first(['id']);

        $prefix = 'QT-'.str_replace('-', '', substr($quoteDate, 0, 7)).'-';

        $prefixLength = strlen($prefix);

        $existingNumbers = $this->quotationRepository
            ->getModel()
            ->newQuery()
            ->where('tally_company_id', $companyId)
            ->where('quote_number', db_grammar()->caseInsensitiveLike(), $prefix.'%')
            ->pluck('quote_number')
            ->all();

        $maxSequence = 0;

        $existingLookup = [];

        foreach ($existingNumbers as $existingNumber) {
            $normalized = strtoupper(trim((string) $existingNumber));

            if ($normalized === '') {
                continue;
            }

            $existingLookup[$normalized] = true;

            $suffix = substr($normalized, $prefixLength);

            if (ctype_digit($suffix)) {
                $maxSequence = max($maxSequence, (int) $suffix);
            }
        }

        $nextSequence = $maxSequence + 1;

        $candidate = $prefix.str_pad((string) $nextSequence, 4, '0', STR_PAD_LEFT);

        while (isset($existingLookup[strtoupper($candidate)])) {
            $nextSequence++;
            $candidate = $prefix.str_pad((string) $nextSequence, 4, '0', STR_PAD_LEFT);
        }

        return $candidate;
    }
}
