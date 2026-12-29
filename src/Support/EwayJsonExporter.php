<?php

namespace OpenTally\BagistoTallySync\Support;

use Carbon\Carbon;

class EwayJsonExporter
{
    /**
     * Supported NIC offline e-Way Bill JSON schema version.
     *
     * @var string
     */
    public const SCHEMA_VERSION = '1.0.04';

    /**
     * Build a NIC offline e-Way Bill payload array from voucher and company attributes.
     *
     * @param  array<string, mixed>  $voucher
     * @param  array<string, mixed>  $company
     * @param  array<int, array<string, mixed>>  $lines
     * @return array<string, mixed>
     */
    public function export(array $voucher, array $company, array $lines = []): array
    {
        $fromGstin = strtoupper((string) ($company['gstin'] ?? 'URP'));

        $toGstin = strtoupper((string) ($voucher['party_gstin'] ?? 'URP'));

        $fromStateCode = $this->resolveStateCode($fromGstin, (int) ($company['state_code'] ?? 0));

        $toStateCode = $this->resolveStateCode($toGstin, (int) ($voucher['to_state_code'] ?? $fromStateCode));

        $isInterState = $fromStateCode > 0
            && $toStateCode > 0
            && $fromStateCode !== $toStateCode;

        $docDate = isset($voucher['voucher_date'])
            ? Carbon::parse((string) $voucher['voucher_date'])->format('d/m/Y')
            : now()->format('d/m/Y');

        $taxableValue = round((float) ($voucher['taxable_amount'] ?? 0), 2);

        $totalTax = round((float) ($voucher['tax_amount'] ?? 0), 2);

        $totalInvoiceValue = round((float) ($voucher['total_amount'] ?? ($taxableValue + $totalTax)), 2);

        $itemList = [];

        foreach ($lines as $index => $line) {
            $gstRate = round((float) ($line['gst_rate'] ?? 0), 2);

            $halfRate = round($gstRate / 2, 2);

            $itemList[] = [
                'itemNo' => $index + 1,
                'productName' => (string) ($line['stock_item_name'] ?? ''),
                'productDesc' => (string) ($line['stock_item_name'] ?? ''),
                'hsnCode' => (int) preg_replace('/[^0-9]/', '', (string) ($line['hsn_code'] ?? '0')),
                'quantity' => round((float) ($line['billed_qty'] ?? $line['actual_qty'] ?? 0), 4),
                'qtyUnit' => strtoupper((string) ($line['unit'] ?? 'NOS')),
                'taxableAmount' => round((float) ($line['amount'] ?? 0), 2),
                'cgstRate' => $isInterState ? 0 : $halfRate,
                'sgstRate' => $isInterState ? 0 : $halfRate,
                'igstRate' => $isInterState ? $gstRate : 0,
                'cessRate' => 0,
            ];
        }

        return [
            'version' => self::SCHEMA_VERSION,
            'billLists' => [
                [
                    'userGstin' => $fromGstin,
                    'supplyType' => (string) ($voucher['supply_type'] ?? 'O'),
                    'subSupplyType' => (int) ($voucher['sub_supply_type'] ?? 1),
                    'docType' => (string) ($voucher['doc_type'] ?? 'INV'),
                    'docNo' => (string) ($voucher['voucher_number'] ?? ''),
                    'docDate' => $docDate,
                    'fromGstin' => $fromGstin,
                    'fromTrdName' => (string) ($company['name'] ?? ''),
                    'fromStateCode' => $fromStateCode,
                    'actualFromStateCode' => $fromStateCode,
                    'toGstin' => $toGstin !== '' ? $toGstin : 'URP',
                    'toTrdName' => (string) ($voucher['party_name'] ?? ''),
                    'toStateCode' => $toStateCode,
                    'actualToStateCode' => $toStateCode,
                    'totalValue' => $taxableValue,
                    'cgstValue' => $isInterState ? 0 : round($totalTax / 2, 2),
                    'sgstValue' => $isInterState ? 0 : round($totalTax / 2, 2),
                    'igstValue' => $isInterState ? $totalTax : 0,
                    'cessValue' => 0,
                    'totInvValue' => $totalInvoiceValue,
                    'transMode' => (int) ($voucher['trans_mode'] ?? 1),
                    'transDistance' => (int) ($voucher['trans_distance'] ?? 0),
                    'itemList' => $itemList,
                ],
            ],
        ];
    }

    /**
     * Encode the NIC offline e-Way Bill payload as pretty-printed JSON.
     *
     * @param  array<string, mixed>  $voucher
     * @param  array<string, mixed>  $company
     * @param  array<int, array<string, mixed>>  $lines
     */
    public function exportJson(array $voucher, array $company, array $lines = []): string
    {
        return (string) json_encode(
            $this->export($voucher, $company, $lines),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
    }

    /**
     * Resolve a two-digit Indian GST state code from a GSTIN or fallback code.
     */
    protected function resolveStateCode(string $gstin, int $fallback): int
    {
        if (preg_match('/^(\d{2})[A-Z0-9]{13}$/', $gstin, $matches)) {
            return (int) $matches[1];
        }

        return $fallback;
    }
}
