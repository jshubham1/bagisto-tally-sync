<?php

namespace OpenTally\BagistoTallySync\Services;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Mpdf\Mpdf;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Models\TallyLedger;
use OpenTally\BagistoTallySync\Models\TallyQuotation;
use OpenTally\BagistoTallySync\Models\TallyVoucher;
use OpenTally\BagistoTallySync\Support\PaiseFormatter;
use OpenTally\BagistoTallySync\Support\SignPresenter;
use OpenTally\BagistoTallySync\Support\TallyLocale;
use OpenTally\BagistoTallySync\Support\UpiQrBuilder;
use SimpleSoftwareIO\QrCode\Facades\QrCode;
use Throwable;

class PdfRendererService
{
    /**
     * Supported invoice PDF template variants.
     *
     * @var array<string, string>
     */
    public const INVOICE_TEMPLATES = [
        'classic' => 'tally_sync::pdf.invoice-classic',
        'modern' => 'tally_sync::pdf.invoice-modern',
        'simple' => 'tally_sync::pdf.invoice-simple',
    ];

    /**
     * Friendly display titles for every supported Tally and SQL mirror report type.
     *
     * @var array<string, string>
     */
    protected const REPORT_TITLES = [
        'profit_and_loss' => 'Profit & Loss Account',
        'balance_sheet' => 'Balance Sheet',
        'trial_balance' => 'Trial Balance',
        'day_book' => 'Day Book',
        'cash_bank' => 'Cash & Bank Summary',
        'cash_flow' => 'Cash Flow Statement',
        'expenses' => 'Direct & Indirect Expenses',
        'voucher_register' => 'Voucher Register',
        'stock_summary' => 'Stock Summary',
        'godown_summary' => 'Godown-wise Stock Summary',
        'batch_summary' => 'Batch & Expiry Stock Summary',
        'reorder_status' => 'Reorder Status Report',
        'pending_sales_orders' => 'Pending Sales Orders',
        'pending_purchase_orders' => 'Pending Purchase Orders',
        'cost_centre_summary' => 'Cost Centre Summary',
        'bills_receivable' => 'Bills Receivable',
        'bills_payable' => 'Bills Payable',
        'gst_summary' => 'GST Summary (GSTR-1 / GSTR-2 / GSTR-3B & HSN)',
        'monthly_business_report' => 'Monthly Business Report',
    ];

    /**
     * Keywords that classify Balance Sheet rows onto the Liabilities side of a T-format statement.
     *
     * @var array<int, string>
     */
    protected const BALANCE_SHEET_LIABILITY_TERMS = [
        'capital',
        'reserve',
        'surplus',
        'loan',
        'liabilit',
        'creditor',
        'duties',
        'taxes',
        'provision',
        'suspense',
        'branch / divisions',
    ];

    /**
     * Keywords that classify Profit & Loss rows onto the Expense (Debit) side of a T-format statement.
     *
     * @var array<int, string>
     */
    protected const PNL_EXPENSE_TERMS = [
        'opening stock',
        'purchase',
        'direct expense',
        'indirect expense',
        'expense',
        'gross profit c/o',
        'nett profit',
        'net profit',
    ];

    /**
     * Build a temporary signed public PDF download URL valid without Admin session login.
     *
     * @param  array<string, mixed>  $extraParams
     */
    public function signedPublicPdfUrl(
        string $type,
        int $id,
        int $companyId,
        array $extraParams = [],
        int $ttlHours = 72,
    ): string {
        $clampedHours = max(1, min(168, $ttlHours));

        $params = array_merge([
            'type' => $type,
            'id' => $id,
            'company_id' => $companyId,
        ], $extraParams);

        return URL::temporarySignedRoute(
            'tally_sync.api.public_pdf',
            now()->addHours($clampedHours),
            $params
        );
    }

    /**
     * Render invoice or Non-GST bill HTML in the requested template variant and locale.
     */
    public function renderInvoiceHtml(
        TallyCompany $company,
        TallyVoucher $voucher,
        string $template = 'classic',
        string $locale = 'en',
        ?string $upiVpa = null,
    ): string {
        $resolvedLocale = TallyLocale::normalize($locale);

        $viewName = self::INVOICE_TEMPLATES[$template] ?? self::INVOICE_TEMPLATES['classic'];

        $voucher->loadMissing(['lines', 'ledgerEntries']);

        $totalPaise = abs(PaiseFormatter::fromDecimal((string) $voucher->total_amount));

        $taxablePaise = abs(PaiseFormatter::fromDecimal((string) $voucher->taxable_amount));

        $totalTaxPaise = abs(PaiseFormatter::fromDecimal((string) $voucher->tax_amount));

        $isNonGstDocument = $company->isNonGstBook()
            && $totalTaxPaise === 0;

        $documentTitle = $this->resolveInvoiceDocumentTitle($voucher, $isNonGstDocument, $resolvedLocale);

        $resolvedVpa = $upiVpa ?? (is_array($company->settings_json) ? ($company->settings_json['upi_vpa'] ?? null) : null);

        $upiData = $this->buildUpiQrData(
            is_string($resolvedVpa) ? $resolvedVpa : null,
            $company->name,
            $totalPaise,
            ($isNonGstDocument ? 'Bill ' : 'Invoice ').($voucher->voucher_number ?? (string) $voucher->id),
            $voucher->voucher_number
        );

        $hsnRows = $isNonGstDocument ? [] : $this->summarizeInvoiceHsn($voucher);

        return View::make($viewName, [
            'company' => $company,
            'voucher' => $voucher,
            'lines' => $voucher->lines,
            'ledgerEntries' => $voucher->ledgerEntries,
            'hsnRows' => $hsnRows,
            'upiUri' => $upiData['uri'],
            'upiQrDataUri' => $upiData['qr_data_uri'],
            'locale' => $resolvedLocale,
            'isOptional' => (bool) $voucher->is_optional,
            'isCancelled' => (bool) $voucher->is_cancelled,
            'isNonGstDocument' => $isNonGstDocument,
            'documentTitle' => $documentTitle,
            'formattedTotal' => PaiseFormatter::formatInr($totalPaise),
            'formattedTaxable' => PaiseFormatter::formatInr($taxablePaise),
            'formattedTax' => PaiseFormatter::formatInr($totalTaxPaise),
        ])->render();
    }

    /**
     * Render a branded GST invoice or Non-GST bill PDF with optional dynamic NPCI UPI QR.
     */
    public function renderInvoicePdf(
        TallyCompany $company,
        TallyVoucher $voucher,
        string $template = 'classic',
        string $locale = 'en',
        ?string $upiVpa = null,
    ): string {
        $resolvedLocale = TallyLocale::normalize($locale);

        $html = $this->renderInvoiceHtml($company, $voucher, $template, $resolvedLocale, $upiVpa);

        return $this->renderHtmlToPdf($html, $resolvedLocale);
    }

    /**
     * Render a branded multi-item Quotation PDF with HSN summary and optional dynamic UPI QR.
     */
    public function renderQuotationPdf(
        TallyCompany $company,
        TallyQuotation $quotation,
        string $locale = 'en',
        ?string $upiVpa = null,
    ): string {
        $resolvedLocale = TallyLocale::normalize($locale);

        $totalPaise = abs(PaiseFormatter::fromDecimal((string) $quotation->total_amount));

        $taxablePaise = abs(PaiseFormatter::fromDecimal((string) $quotation->taxable_amount));

        $taxPaise = abs(PaiseFormatter::fromDecimal((string) $quotation->tax_amount));

        $resolvedVpa = $upiVpa ?? (is_array($company->settings_json) ? ($company->settings_json['upi_vpa'] ?? null) : null);

        $upiData = $this->buildUpiQrData(
            is_string($resolvedVpa) ? $resolvedVpa : null,
            $company->name,
            $totalPaise,
            'Quotation '.$quotation->quote_number,
            $quotation->quote_number
        );

        $rawItems = is_array($quotation->items_json) ? $quotation->items_json : [];

        $formattedItems = [];

        $hsnGrouped = [];

        foreach ($rawItems as $item) {
            if (! is_array($item)) {
                continue;
            }

            $ratePaise = isset($item['rate_paise'])
                ? (int) $item['rate_paise']
                : PaiseFormatter::fromDecimal((string) ($item['rate'] ?? '0'));

            $lineTaxablePaise = isset($item['taxable_paise'])
                ? (int) $item['taxable_paise']
                : (int) round(((float) ($item['qty'] ?? 0)) * $ratePaise);

            $lineTaxPaise = isset($item['tax_paise'])
                ? (int) $item['tax_paise']
                : (int) round($lineTaxablePaise * (((float) ($item['gst_rate'] ?? 0)) / 100));

            $lineTotalPaise = isset($item['line_total_paise'])
                ? (int) $item['line_total_paise']
                : ($lineTaxablePaise + $lineTaxPaise);

            $formattedItems[] = array_merge($item, [
                'rate_formatted' => PaiseFormatter::formatInr($ratePaise),
                'taxable_formatted' => PaiseFormatter::formatInr($lineTaxablePaise),
                'tax_formatted' => PaiseFormatter::formatInr($lineTaxPaise),
                'total_formatted' => PaiseFormatter::formatInr($lineTotalPaise),
            ]);

            $hsn = (string) (($item['hsn_code'] ?? '') !== '' ? $item['hsn_code'] : 'N/A');

            $rateKey = number_format((float) ($item['gst_rate'] ?? 0), 2, '.', '');

            $key = "{$hsn}|{$rateKey}";

            if (! isset($hsnGrouped[$key])) {
                $hsnGrouped[$key] = [
                    'hsn_code' => $hsn,
                    'gst_rate' => $rateKey,
                    'taxable_paise' => 0,
                    'tax_paise' => 0,
                ];
            }

            $hsnGrouped[$key]['taxable_paise'] += $lineTaxablePaise;
            $hsnGrouped[$key]['tax_paise'] += $lineTaxPaise;
        }

        $hsnRows = [];

        foreach ($hsnGrouped as $hsnRow) {
            $hsnRows[] = [
                'hsn_code' => $hsnRow['hsn_code'],
                'gst_rate' => $hsnRow['gst_rate'],
                'taxable_formatted' => PaiseFormatter::formatInr($hsnRow['taxable_paise']),
                'tax_formatted' => PaiseFormatter::formatInr($hsnRow['tax_paise']),
            ];
        }

        $html = View::make('tally_sync::pdf.quotation', [
            'company' => $company,
            'quotation' => $quotation,
            'items' => $formattedItems,
            'hsnRows' => $hsnRows,
            'upiUri' => $upiData['uri'],
            'upiQrDataUri' => $upiData['qr_data_uri'],
            'locale' => $resolvedLocale,
            'formattedTaxable' => PaiseFormatter::formatInr($taxablePaise),
            'formattedTax' => PaiseFormatter::formatInr($taxPaise),
            'formattedTotal' => PaiseFormatter::formatInr($totalPaise),
        ])->render();

        return $this->renderHtmlToPdf($html, $resolvedLocale);
    }

    /**
     * Render structured HTML for any Tally financial, inventory, register, or GST report.
     *
     * @param  array{from: string, to: string, fy_label: string}  $period
     * @param  array<string, mixed>  $data
     */
    public function renderFinancialReportHtml(
        TallyCompany $company,
        string $reportType,
        array $period,
        array $data,
        string $locale = 'en',
    ): string {
        $resolvedLocale = TallyLocale::normalize($locale);

        $structured = $this->normalizeReportTables($reportType, $data);

        return View::make('tally_sync::pdf.financial-report', [
            'company' => $company,
            'reportType' => $reportType,
            'period' => $period,
            'structured' => $structured,
            'locale' => $resolvedLocale,
            'generatedAt' => now('Asia/Kolkata')->format('d M Y H:i').' IST',
        ])->render();
    }

    /**
     * Render a structured multi-table PDF document for any financial, inventory, or GST report.
     *
     * @param  array{from: string, to: string, fy_label: string}  $period
     * @param  array<string, mixed>  $data
     */
    public function renderFinancialReportPdf(
        TallyCompany $company,
        string $reportType,
        array $period,
        array $data,
        string $locale = 'en',
    ): string {
        $resolvedLocale = TallyLocale::normalize($locale);

        $html = $this->renderFinancialReportHtml($company, $reportType, $period, $data, $resolvedLocale);

        return $this->renderHtmlToPdf($html, $resolvedLocale);
    }

    /**
     * Normalize any Tally XML snapshot or SQL mirror report dataset into clean renderable tables.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function normalizeReportTables(string $reportType, array $data, array $options = []): array
    {
        $title = self::REPORT_TITLES[$reportType] ?? ucwords(str_replace('_', ' ', $reportType));

        $mode = (string) ($data['mode'] ?? 'snapshot');

        $metadata = [];

        if ($mode === 'day_book') {
            return $this->normalizeDayBook($title, $data, $options);
        }

        if ($mode === 'cash_bank') {
            return $this->normalizeCashBank($title, $data);
        }

        if ($mode === 'expenses') {
            return $this->normalizeExpenses($title, $data);
        }

        if ($mode === 'voucher_register') {
            return $this->normalizeVoucherRegister($title, $data);
        }

        if ($mode === 'gst_summary') {
            return $this->normalizeGstSummary($title, $data, $options);
        }

        if ($mode === 'monthly_business_report') {
            return $this->normalizeMonthlySummary($title, $data);
        }

        $snapshot = is_array($data['snapshot'] ?? null) ? $data['snapshot'] : null;

        if ($snapshot === null) {
            return [
                'title' => $title,
                'layout' => 'empty',
                'metadata' => [],
                'summary_cards' => [],
                'sections' => [],
            ];
        }

        $metadata = [
            'fetched_at' => $snapshot['fetched_at'] ?? null,
            'is_balanced' => $snapshot['is_balanced'] ?? null,
            'alt_mst_id' => $snapshot['alt_mst_id'] ?? null,
            'alt_vch_id' => $snapshot['alt_vch_id'] ?? null,
        ];

        $payload = is_array($snapshot['payload'] ?? null) ? $snapshot['payload'] : [];

        return match ($reportType) {
            'profit_and_loss', 'balance_sheet' => $this->normalizeDualStatement($reportType, $title, $payload, $metadata),
            'trial_balance' => $this->normalizeTrialBalance($title, $payload, $metadata),
            'cash_flow' => $this->normalizeCashFlow($title, $payload, $metadata),
            'stock_summary', 'godown_summary', 'pending_sales_orders', 'pending_purchase_orders' => $this->normalizeDspStockRows($reportType, $title, $payload, $metadata),
            'batch_summary' => $this->normalizeBatchSummary($title, $payload, $metadata),
            'reorder_status' => $this->normalizeReorderStatus($title, $payload, $metadata),
            'cost_centre_summary' => $this->normalizeCostCentres($title, $payload, $metadata),
            'bills_receivable', 'bills_payable' => $this->normalizeNativeBills($title, $payload, $metadata),
            default => $this->normalizeKeyValueFallback($title, $payload, $metadata),
        };
    }

    /**
     * Render a Party Ledger Statement PDF in Summary or Detailed mode.
     *
     * @param  array<string, mixed>  $statementData
     */
    public function renderLedgerStatementPdf(
        TallyCompany $company,
        TallyLedger $ledger,
        array $statementData,
        string $locale = 'en',
    ): string {
        $resolvedLocale = TallyLocale::normalize($locale);

        $html = View::make('tally_sync::pdf.ledger-statement', [
            'company' => $company,
            'ledger' => $ledger,
            'statement' => $statementData,
            'locale' => $resolvedLocale,
        ])->render();

        return $this->renderHtmlToPdf($html, $resolvedLocale);
    }

    /**
     * Render a Monthly Business Report PDF summarizing KPIs, top parties, ageing, and GST.
     *
     * @param  array<string, mixed>  $reportData
     */
    public function renderMonthlyReportPdf(
        TallyCompany $company,
        array $reportData,
        string $locale = 'en',
    ): string {
        $resolvedLocale = TallyLocale::normalize($locale);

        $html = View::make('tally_sync::pdf.monthly-report', [
            'company' => $company,
            'report' => $reportData,
            'locale' => $resolvedLocale,
        ])->render();

        return $this->renderHtmlToPdf($html, $resolvedLocale);
    }

    /**
     * Render a printable Emergency Recovery Card PDF with QR code and three-step restore instructions.
     */
    public function renderRecoveryCardPdf(
        TallyCompany $company,
        string $recoveryKey,
        string $keyFingerprint,
        string $locale = 'en',
    ): string {
        $resolvedLocale = TallyLocale::normalize($locale);

        $qrDataUri = $this->generateQrDataUri($recoveryKey, 140);

        $html = View::make('tally_sync::pdf.recovery-card', [
            'company' => $company,
            'recoveryKey' => $recoveryKey,
            'keyFingerprint' => $keyFingerprint,
            'qrDataUri' => $qrDataUri,
            'generatedAt' => now('Asia/Kolkata')->format('d M Y H:i').' IST',
            'locale' => $resolvedLocale,
        ])->render();

        return $this->renderHtmlToPdf($html, $resolvedLocale);
    }

    /**
     * Render a print-ready 58mm or 80mm thermal POS slip HTML document.
     */
    public function renderThermalHtml(
        TallyCompany $company,
        TallyVoucher $voucher,
        int $widthMm = 80,
        string $locale = 'en',
        ?string $upiVpa = null,
    ): string {
        $resolvedWidth = $widthMm === 58 ? 58 : 80;

        $resolvedLocale = TallyLocale::normalize($locale);

        $voucher->loadMissing(['lines']);

        $totalPaise = abs(PaiseFormatter::fromDecimal((string) $voucher->total_amount));

        $totalTaxPaise = abs(PaiseFormatter::fromDecimal((string) $voucher->tax_amount));

        $isNonGstDocument = $company->isNonGstBook()
            && $totalTaxPaise === 0;

        $documentTitle = $this->resolveInvoiceDocumentTitle($voucher, $isNonGstDocument, $resolvedLocale);

        $resolvedVpa = $upiVpa ?? (is_array($company->settings_json) ? ($company->settings_json['upi_vpa'] ?? null) : null);

        $upiData = $this->buildUpiQrData(
            is_string($resolvedVpa) ? $resolvedVpa : null,
            $company->name,
            $totalPaise,
            'Bill '.($voucher->voucher_number ?? (string) $voucher->id),
            $voucher->voucher_number
        );

        return View::make('tally_sync::pdf.thermal-receipt', [
            'company' => $company,
            'voucher' => $voucher,
            'lines' => $voucher->lines,
            'widthMm' => $resolvedWidth,
            'upiUri' => $upiData['uri'],
            'upiQrDataUri' => $upiData['qr_data_uri'],
            'formattedTotal' => PaiseFormatter::formatInr($totalPaise),
            'locale' => $resolvedLocale,
            'isNonGstDocument' => $isNonGstDocument,
            'documentTitle' => $documentTitle,
        ])->render();
    }

    /**
     * Route HTML rendering to DomPDF (en and hi_Latn) or mPDF (hi_IN Devanagari).
     */
    public function renderHtmlToPdf(string $html, string $locale = 'en', string $paper = 'a4'): string
    {
        $resolvedLocale = TallyLocale::normalize($locale);

        if ($resolvedLocale === TallyLocale::HINDI) {
            return $this->renderWithMpdf($html, $paper);
        }

        return Pdf::loadHTML($html)
            ->setPaper($paper, 'portrait')
            ->setOption('defaultFont', 'DejaVu Sans')
            ->setOption('isHtml5ParserEnabled', true)
            ->output();
    }

    /**
     * Resolve the localized document title for GST invoices versus Non-GST bills and estimates.
     */
    protected function resolveInvoiceDocumentTitle(
        TallyVoucher $voucher,
        bool $isNonGstDocument,
        string $locale,
    ): string {
        if ($isNonGstDocument) {
            return tally_t('tally_sync::app.books.pdf-non-gst-title', [], $locale);
        }

        $voucherType = trim((string) $voucher->voucher_type);

        if (
            $voucher->voucher_type_parent === 'sales'
            || strcasecmp($voucherType, 'sales') === 0
        ) {
            return tally_t('tally_sync::app.books.pdf-gst-title', [], $locale);
        }

        return $voucherType !== '' ? $voucherType : tally_t('tally_sync::app.books.pdf-gst-title', [], $locale);
    }

    /**
     * Render Devanagari Hindi HTML cleanly via mPDF with OpenType script shaping enabled.
     */
    protected function renderWithMpdf(string $html, string $paper = 'A4'): string
    {
        $tempDir = rtrim(sys_get_temp_dir(), '/').'/opentally-mpdf';

        if (! is_dir($tempDir)) {
            @mkdir($tempDir, 0775, true);
        }

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => strtoupper($paper),
            'default_font' => 'freesans',
            'tempDir' => $tempDir,
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
        ]);

        $mpdf->WriteHTML($html);

        return (string) $mpdf->Output('', 'S');
    }

    /**
     * Build dynamic NPCI UPI URI and embedded SVG QR data URI when a valid VPA is configured.
     *
     * @return array{uri: string|null, qr_data_uri: string|null}
     */
    protected function buildUpiQrData(
        ?string $vpa,
        string $payeeName,
        int $amountPaise,
        ?string $note,
        ?string $ref,
    ): array {
        if (
            $vpa === null
            || trim($vpa) === ''
            || $amountPaise <= 0
        ) {
            return [
                'uri' => null,
                'qr_data_uri' => null,
            ];
        }

        try {
            $uri = UpiQrBuilder::buildFromPaise($vpa, $payeeName, $amountPaise, $note, $ref);
        } catch (Throwable) {
            return [
                'uri' => null,
                'qr_data_uri' => null,
            ];
        }

        return [
            'uri' => $uri,
            'qr_data_uri' => $this->generateQrDataUri($uri, 110),
        ];
    }

    /**
     * Generate a base64-encoded inline SVG data URI QR code without requiring imagick.
     */
    protected function generateQrDataUri(string $payload, int $size = 110): ?string
    {
        try {
            $svg = (string) QrCode::format('svg')->size($size)->margin(1)->generate($payload);

            return 'data:image/svg+xml;base64,'.base64_encode($svg);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Group voucher lines by HSN code and GST slab for invoice tax summary tables.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function summarizeInvoiceHsn(TallyVoucher $voucher): array
    {
        $grouped = [];

        foreach ($voucher->lines as $line) {
            $hsn = $line->hsn_code ?: 'N/A';

            $rate = number_format((float) $line->gst_rate, 2, '.', '');

            $key = "{$hsn}|{$rate}";

            $linePaise = abs(PaiseFormatter::fromDecimal((string) $line->amount));

            if (! isset($grouped[$key])) {
                $grouped[$key] = [
                    'hsn_code' => $hsn,
                    'gst_rate' => $rate,
                    'taxable_paise' => 0,
                    'tax_paise' => 0,
                ];
            }

            $grouped[$key]['taxable_paise'] += $linePaise;
            $grouped[$key]['tax_paise'] += (int) round($linePaise * ((float) $line->gst_rate / 100));
        }

        $rows = [];

        foreach ($grouped as $item) {
            $rows[] = [
                'hsn_code' => $item['hsn_code'],
                'gst_rate' => $item['gst_rate'],
                'taxable_formatted' => PaiseFormatter::formatInr($item['taxable_paise']),
                'tax_formatted' => PaiseFormatter::formatInr($item['tax_paise']),
            ];
        }

        return $rows;
    }

    /**
     * Normalize Profit & Loss or Balance Sheet rows into T-format columns or hierarchical table.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    protected function normalizeDualStatement(string $reportType, string $title, array $payload, array $metadata): array
    {
        $rawRows = is_array($payload['rows'] ?? null) ? $payload['rows'] : [];

        if ($rawRows === []) {
            if (
                $reportType === 'balance_sheet'
                && (
                    is_array($payload['liabilities'] ?? null)
                    || is_array($payload['assets'] ?? null)
                )
            ) {
                return $this->normalizeBalanceSheetSummary($title, $payload, $metadata);
            }

            if ($reportType === 'profit_and_loss') {
                return $this->normalizeProfitAndLossSummary($title, $payload, $metadata);
            }

            return $this->normalizeKeyValueFallback($title, $payload, $metadata);
        }

        $isPnl = $reportType === 'profit_and_loss';

        $leftRows = [];

        $rightRows = [];

        $leftTotalPaise = 0;

        $rightTotalPaise = 0;

        $flatTableRows = [];

        foreach ($rawRows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $name = (string) ($row['name'] ?? '');

            $subPaise = $this->extractOptionalPaise($row['sub_amount'] ?? null);

            $mainPaise = $this->extractOptionalPaise($row['main_amount'] ?? null);

            $effectivePaise = $mainPaise ?? $subPaise ?? 0;

            $isSubLine = $subPaise !== null && $mainPaise === null;

            $isTotal = str_contains(strtolower($name), 'total')
                || str_contains(strtolower($name), 'nett profit')
                || str_contains(strtolower($name), 'net profit')
                || str_contains(strtolower($name), 'gross profit');

            $formatted = [
                'name' => $name,
                'sub_amount' => $subPaise !== null ? PaiseFormatter::formatInr(abs($subPaise)) : '',
                'main_amount' => $mainPaise !== null ? PaiseFormatter::formatInr(abs($mainPaise)) : '',
                'indent' => $isSubLine ? 1 : 0,
                'is_total' => $isTotal,
            ];

            $flatTableRows[] = [
                'cells' => [$name, $formatted['sub_amount'], $formatted['main_amount']],
                'indent' => $formatted['indent'],
                'is_total' => $isTotal,
            ];

            $side = $this->classifyDualStatementSide($reportType, $name, $effectivePaise);

            if ($side === 'left') {
                $leftRows[] = $formatted;

                if ($mainPaise !== null) {
                    $leftTotalPaise += abs($mainPaise);
                }
            } else {
                $rightRows[] = $formatted;

                if ($mainPaise !== null) {
                    $rightTotalPaise += abs($mainPaise);
                }
            }
        }

        if (
            $leftRows !== []
            && $rightRows !== []
        ) {
            return [
                'title' => $title,
                'layout' => 't_account',
                'metadata' => $metadata,
                'summary_cards' => [
                    [
                        'label' => $isPnl ? 'Expenses & Debit Side' : 'Liabilities & Capital',
                        'value' => PaiseFormatter::formatInr($leftTotalPaise),
                    ],
                    [
                        'label' => $isPnl ? 'Income & Credit Side' : 'Assets',
                        'value' => PaiseFormatter::formatInr($rightTotalPaise),
                    ],
                ],
                'left_section' => [
                    'title' => $isPnl ? 'Expenses / Debit' : 'Liabilities',
                    'rows' => $leftRows,
                    'total' => PaiseFormatter::formatInr($leftTotalPaise),
                ],
                'right_section' => [
                    'title' => $isPnl ? 'Income / Credit' : 'Assets',
                    'rows' => $rightRows,
                    'total' => PaiseFormatter::formatInr($rightTotalPaise),
                ],
                'sections' => [],
            ];
        }

        return [
            'title' => $title,
            'layout' => 'table',
            'metadata' => $metadata,
            'summary_cards' => [],
            'sections' => [
                [
                    'title' => $title,
                    'columns' => [
                        ['label' => 'Particulars', 'align' => 'left'],
                        ['label' => 'Sub Amount', 'align' => 'right'],
                        ['label' => 'Main Amount', 'align' => 'right'],
                    ],
                    'rows' => $flatTableRows,
                ],
            ],
        ];
    }

    /**
     * Normalize Trial Balance rows with Opening, Debit, Credit, and Closing columns.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    protected function normalizeTrialBalance(string $title, array $payload, array $metadata): array
    {
        $rawRows = is_array($payload['rows'] ?? null) ? $payload['rows'] : [];

        if ($rawRows === []) {
            if (
                is_array($payload['groups'] ?? null)
                && $payload['groups'] !== []
            ) {
                return $this->normalizeTrialBalanceGroups($title, $payload, $metadata);
            }

            return $this->normalizeKeyValueFallback($title, $payload, $metadata);
        }

        $tableRows = [];

        $sumDebit = 0;

        $sumCredit = 0;

        foreach ($rawRows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $opening = (int) ($row['opening_paise'] ?? 0);

            $debit = abs((int) ($row['debit_totals_paise'] ?? 0));

            $credit = abs((int) ($row['credit_totals_paise'] ?? 0));

            $closing = (int) ($row['closing_paise'] ?? 0);

            $sumDebit += $debit;

            $sumCredit += $credit;

            $tableRows[] = [
                'cells' => [
                    (string) ($row['name'] ?? ''),
                    (string) ($row['parent'] ?? ''),
                    SignPresenter::presentFromPaise($opening),
                    PaiseFormatter::formatInr($debit),
                    PaiseFormatter::formatInr($credit),
                    SignPresenter::presentFromPaise($closing),
                ],
                'indent' => 0,
                'is_total' => false,
            ];
        }

        $totalDebits = abs((int) ($payload['total_debits_paise'] ?? $sumDebit));

        $totalCredits = abs((int) ($payload['total_credits_paise'] ?? $sumCredit));

        $closingDiff = (int) ($payload['total_closing_diff_paise'] ?? 0);

        return [
            'title' => $title,
            'layout' => 'table',
            'metadata' => $metadata,
            'summary_cards' => [
                ['label' => 'Ledgers', 'value' => (string) count($tableRows)],
                ['label' => 'Total Debit', 'value' => PaiseFormatter::formatInr($totalDebits)],
                ['label' => 'Total Credit', 'value' => PaiseFormatter::formatInr($totalCredits)],
                ['label' => 'Closing Diff', 'value' => SignPresenter::presentFromPaise($closingDiff)],
            ],
            'sections' => [
                [
                    'title' => 'Ledger-wise Trial Balance',
                    'columns' => [
                        ['label' => 'Ledger', 'align' => 'left'],
                        ['label' => 'Group', 'align' => 'left'],
                        ['label' => 'Opening', 'align' => 'right'],
                        ['label' => 'Debit', 'align' => 'right'],
                        ['label' => 'Credit', 'align' => 'right'],
                        ['label' => 'Closing', 'align' => 'right'],
                    ],
                    'rows' => $tableRows,
                    'footer' => [
                        'Totals',
                        '',
                        SignPresenter::presentFromPaise((int) ($payload['total_opening_paise'] ?? 0)),
                        PaiseFormatter::formatInr($totalDebits),
                        PaiseFormatter::formatInr($totalCredits),
                        SignPresenter::presentFromPaise($closingDiff),
                    ],
                ],
            ],
        ];
    }

    /**
     * Normalize Cash Flow Statement rows into a structured table.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    protected function normalizeCashFlow(string $title, array $payload, array $metadata): array
    {
        $rawRows = is_array($payload['rows'] ?? null) ? $payload['rows'] : [];

        if ($rawRows === []) {
            return $this->normalizeKeyValueFallback($title, $payload, $metadata);
        }

        $tableRows = [];

        foreach ($rawRows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $subPaise = $this->extractOptionalPaise($row['sub_amount'] ?? null);

            $mainPaise = $this->extractOptionalPaise($row['main_amount'] ?? null);

            $tableRows[] = [
                'cells' => [
                    (string) ($row['name'] ?? ''),
                    $subPaise !== null ? SignPresenter::presentFromPaise($subPaise) : '',
                    $mainPaise !== null ? SignPresenter::presentFromPaise($mainPaise) : '',
                ],
                'indent' => ($subPaise !== null && $mainPaise === null) ? 1 : 0,
                'is_total' => str_contains(strtolower((string) ($row['name'] ?? '')), 'net'),
            ];
        }

        return [
            'title' => $title,
            'layout' => 'table',
            'metadata' => $metadata,
            'summary_cards' => [],
            'sections' => [
                [
                    'title' => 'Cash Inflow & Outflow',
                    'columns' => [
                        ['label' => 'Particulars', 'align' => 'left'],
                        ['label' => 'Sub Flow', 'align' => 'right'],
                        ['label' => 'Net Flow', 'align' => 'right'],
                    ],
                    'rows' => $tableRows,
                ],
            ],
        ];
    }

    /**
     * Normalize Stock Summary, Godown Summary, and Pending SO/PO snapshots into structured tables.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    protected function normalizeDspStockRows(string $reportType, string $title, array $payload, array $metadata): array
    {
        $rawRows = is_array($payload['rows'] ?? null) ? $payload['rows'] : [];

        if ($rawRows === []) {
            if (
                is_array($payload['groups'] ?? null)
                && $payload['groups'] !== []
            ) {
                return $this->normalizeStockSummaryGroups($title, $payload, $metadata);
            }

            return $this->normalizeKeyValueFallback($title, $payload, $metadata);
        }

        $isOrder = in_array($reportType, ['pending_sales_orders', 'pending_purchase_orders'], true);

        $tableRows = [];

        $totalValuePaise = 0;

        foreach ($rawRows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $valPaise = $this->extractOptionalPaise($row['closing_value'] ?? null) ?? 0;

            $totalValuePaise += abs($valPaise);

            $qtyDisplay = (string) ($row['closing_qty_display'] ?? '');

            if ($qtyDisplay === '') {
                $qtyDisplay = rtrim(rtrim(number_format((float) ($row['closing_qty'] ?? 0), 4, '.', ''), '0'), '.');
            }

            $rate = isset($row['closing_rate'])
                ? PaiseFormatter::formatInrDecimal(number_format((float) $row['closing_rate'], 2, '.', ''))
                : '—';

            $tableRows[] = [
                'cells' => [
                    (string) ($row['name'] ?? ''),
                    $qtyDisplay,
                    $rate,
                    PaiseFormatter::formatInr(abs($valPaise)),
                ],
                'indent' => 0,
                'is_total' => false,
            ];
        }

        return [
            'title' => $title,
            'layout' => 'table',
            'metadata' => $metadata,
            'summary_cards' => [
                ['label' => 'Line Count', 'value' => (string) count($tableRows)],
                ['label' => $isOrder ? 'Pending Value' : 'Total Stock Value', 'value' => PaiseFormatter::formatInr($totalValuePaise)],
            ],
            'sections' => [
                [
                    'title' => $title,
                    'columns' => [
                        ['label' => $isOrder ? 'Item / Order' : 'Particulars', 'align' => 'left'],
                        ['label' => $isOrder ? 'Pending Qty' : 'Closing Qty', 'align' => 'right'],
                        ['label' => 'Rate', 'align' => 'right'],
                        ['label' => $isOrder ? 'Pending Value' : 'Closing Value', 'align' => 'right'],
                    ],
                    'rows' => $tableRows,
                    'footer' => ['Total', '', '', PaiseFormatter::formatInr($totalValuePaise)],
                ],
            ],
        ];
    }

    /**
     * Normalize Batch & Expiry snapshot items into a structured table.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    protected function normalizeBatchSummary(string $title, array $payload, array $metadata): array
    {
        $items = is_array($payload['items'] ?? null)
            ? $payload['items']
            : (is_array($payload['rows'] ?? null) ? $payload['rows'] : []);

        if ($items === []) {
            return $this->normalizeKeyValueFallback($title, $payload, $metadata);
        }

        $tableRows = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $itemName = (string) ($item['name'] ?? $item['stock_item_name'] ?? '');

            $batches = is_array($item['batches'] ?? null) ? $item['batches'] : [];

            if ($batches !== []) {
                foreach ($batches as $batch) {
                    if (! is_array($batch)) {
                        continue;
                    }

                    $mfgExp = trim((string) ($batch['mfg_date'] ?? '').' / '.(string) ($batch['expiry_date'] ?? ''), ' /');

                    $valPaise = $this->extractOptionalPaise($batch['closing_value'] ?? ($batch['closing_value_paise'] ?? null)) ?? 0;

                    $tableRows[] = [
                        'cells' => [
                            $itemName,
                            (string) ($batch['batch_name'] ?? $batch['name'] ?? 'Primary Batch'),
                            (string) ($batch['godown_name'] ?? 'Main'),
                            $mfgExp !== '' ? $mfgExp : '—',
                            rtrim(rtrim(number_format((float) ($batch['closing_qty'] ?? $batch['qty'] ?? 0), 4, '.', ''), '0'), '.'),
                            PaiseFormatter::formatInr(abs($valPaise)),
                        ],
                        'indent' => 0,
                        'is_total' => false,
                    ];
                }

                continue;
            }

            $valPaise = $this->extractOptionalPaise($item['closing_value'] ?? ($item['closing_value_paise'] ?? null)) ?? 0;

            $mfgExp = trim((string) ($item['mfg_date'] ?? '').' / '.(string) ($item['expiry_date'] ?? ''), ' /');

            $tableRows[] = [
                'cells' => [
                    $itemName,
                    (string) ($item['batch_name'] ?? 'Primary Batch'),
                    (string) ($item['godown_name'] ?? 'Main'),
                    $mfgExp !== '' ? $mfgExp : '—',
                    (string) ($item['closing_qty_display'] ?? rtrim(rtrim(number_format((float) ($item['closing_qty'] ?? 0), 4, '.', ''), '0'), '.')),
                    PaiseFormatter::formatInr(abs($valPaise)),
                ],
                'indent' => 0,
                'is_total' => false,
            ];
        }

        return [
            'title' => $title,
            'layout' => 'table',
            'metadata' => $metadata,
            'summary_cards' => [
                ['label' => 'Batch Entries', 'value' => (string) count($tableRows)],
            ],
            'sections' => [
                [
                    'title' => 'Batch & Expiry Breakdown',
                    'columns' => [
                        ['label' => 'Stock Item', 'align' => 'left'],
                        ['label' => 'Batch', 'align' => 'left'],
                        ['label' => 'Godown', 'align' => 'left'],
                        ['label' => 'Mfg / Expiry', 'align' => 'left'],
                        ['label' => 'Qty', 'align' => 'right'],
                        ['label' => 'Value', 'align' => 'right'],
                    ],
                    'rows' => $tableRows,
                ],
            ],
        ];
    }

    /**
     * Normalize Reorder Status snapshot rows into a structured procurement table.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    protected function normalizeReorderStatus(string $title, array $payload, array $metadata): array
    {
        $rawRows = is_array($payload['rows'] ?? null) ? $payload['rows'] : [];

        if ($rawRows === []) {
            return $this->normalizeKeyValueFallback($title, $payload, $metadata);
        }

        $tableRows = [];

        foreach ($rawRows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $unit = (string) ($row['base_unit'] ?? '');

            $suffix = $unit !== '' ? ' '.$unit : '';

            $tableRows[] = [
                'cells' => [
                    (string) ($row['name'] ?? ''),
                    (string) ($row['parent'] ?? 'Primary'),
                    rtrim(rtrim(number_format((float) ($row['closing_qty'] ?? 0), 4, '.', ''), '0'), '.').$suffix,
                    rtrim(rtrim(number_format((float) ($row['reorder_level'] ?? 0), 4, '.', ''), '0'), '.').$suffix,
                    rtrim(rtrim(number_format((float) ($row['min_order_qty'] ?? 0), 4, '.', ''), '0'), '.').$suffix,
                    rtrim(rtrim(number_format((float) ($row['shortfall'] ?? 0), 4, '.', ''), '0'), '.').$suffix,
                ],
                'indent' => 0,
                'is_total' => false,
            ];
        }

        return [
            'title' => $title,
            'layout' => 'table',
            'metadata' => $metadata,
            'summary_cards' => [
                ['label' => 'Items Evaluated', 'value' => (string) count($tableRows)],
            ],
            'sections' => [
                [
                    'title' => 'Low Stock & Reorder Shortfalls',
                    'columns' => [
                        ['label' => 'Stock Item', 'align' => 'left'],
                        ['label' => 'Group', 'align' => 'left'],
                        ['label' => 'Closing Qty', 'align' => 'right'],
                        ['label' => 'Reorder Level', 'align' => 'right'],
                        ['label' => 'Min Order Qty', 'align' => 'right'],
                        ['label' => 'Shortfall', 'align' => 'right'],
                    ],
                    'rows' => $tableRows,
                ],
            ],
        ];
    }

    /**
     * Normalize Cost Centre Summary snapshot rows into a structured table.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    protected function normalizeCostCentres(string $title, array $payload, array $metadata): array
    {
        $rawRows = is_array($payload['rows'] ?? null) ? $payload['rows'] : [];

        if ($rawRows === []) {
            return $this->normalizeKeyValueFallback($title, $payload, $metadata);
        }

        $tableRows = [];

        foreach ($rawRows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $tableRows[] = [
                'cells' => [
                    (string) ($row['name'] ?? ''),
                    (string) ($row['parent'] ?? 'Primary'),
                    SignPresenter::presentFromPaise((int) ($row['opening_balance_paise'] ?? 0)),
                    SignPresenter::presentFromPaise((int) ($row['closing_balance_paise'] ?? 0)),
                ],
                'indent' => 0,
                'is_total' => false,
            ];
        }

        return [
            'title' => $title,
            'layout' => 'table',
            'metadata' => $metadata,
            'summary_cards' => [
                ['label' => 'Cost Centres', 'value' => (string) count($tableRows)],
            ],
            'sections' => [
                [
                    'title' => 'Cost Centre Balances',
                    'columns' => [
                        ['label' => 'Cost Centre', 'align' => 'left'],
                        ['label' => 'Parent Category', 'align' => 'left'],
                        ['label' => 'Opening Balance', 'align' => 'right'],
                        ['label' => 'Closing Balance', 'align' => 'right'],
                    ],
                    'rows' => $tableRows,
                ],
            ],
        ];
    }

    /**
     * Normalize native Tally Bills Receivable or Bills Payable snapshot rows.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    protected function normalizeNativeBills(string $title, array $payload, array $metadata): array
    {
        $rawRows = is_array($payload['rows'] ?? null) ? $payload['rows'] : [];

        if ($rawRows === []) {
            return $this->normalizeKeyValueFallback($title, $payload, $metadata);
        }

        $tableRows = [];

        $totalPending = 0;

        foreach ($rawRows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $pendingPaise = $this->extractOptionalPaise($row['pending_amount'] ?? null) ?? 0;

            $totalPending += $pendingPaise;

            $tableRows[] = [
                'cells' => [
                    (string) ($row['bill_ref'] ?? ''),
                    (string) ($row['bill_date'] ?? ''),
                    (string) ($row['party_name'] ?? ''),
                    (string) ($row['due_date'] ?? '—'),
                    (string) ((int) ($row['overdue_days'] ?? 0)).'d',
                    SignPresenter::presentFromPaise($pendingPaise),
                ],
                'indent' => 0,
                'is_total' => false,
            ];
        }

        return [
            'title' => $title,
            'layout' => 'table',
            'metadata' => $metadata,
            'summary_cards' => [
                ['label' => 'Pending Bills', 'value' => (string) count($tableRows)],
                ['label' => 'Total Pending', 'value' => SignPresenter::presentFromPaise($totalPending)],
            ],
            'sections' => [
                [
                    'title' => $title,
                    'columns' => [
                        ['label' => 'Bill Ref', 'align' => 'left'],
                        ['label' => 'Bill Date', 'align' => 'left'],
                        ['label' => 'Party', 'align' => 'left'],
                        ['label' => 'Due Date', 'align' => 'left'],
                        ['label' => 'Overdue', 'align' => 'right'],
                        ['label' => 'Pending Amount', 'align' => 'right'],
                    ],
                    'rows' => $tableRows,
                    'footer' => ['Total', '', '', '', '', SignPresenter::presentFromPaise($totalPending)],
                ],
            ],
        ];
    }

    /**
     * Normalize Day Book SQL mirror rows into a structured table.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    protected function normalizeDayBook(string $title, array $data, array $options = []): array
    {
        $rows = is_array($data['rows'] ?? null) ? $data['rows'] : [];

        $tableRows = [];

        $computedTotalPaise = 0;

        foreach ($rows as $row) {
            $r = (array) $row;

            $amountRaw = $r['total_amount'] ?? null;

            $amountDisplay = $amountRaw === null
                ? 'Restricted'
                : PaiseFormatter::formatInrDecimal((string) $amountRaw);

            if ($amountRaw !== null) {
                $computedTotalPaise += abs(PaiseFormatter::fromDecimal((string) $amountRaw));
            }

            $status = ! empty($r['is_cancelled'])
                ? 'Cancelled'
                : (! empty($r['is_optional']) ? 'Optional' : 'Confirmed');

            $tableRows[] = [
                'cells' => [
                    (string) ($r['voucher_date'] ?? ''),
                    (string) (($r['voucher_number'] ?? '') !== '' ? $r['voucher_number'] : '#'.($r['id'] ?? '')),
                    (string) ($r['voucher_type'] ?? ''),
                    (string) ($r['party_name'] ?? '—'),
                    $status,
                    $amountDisplay,
                ],
                'indent' => 0,
                'is_total' => false,
            ];
        }

        $totalEntries = (int) ($data['total_count'] ?? count($tableRows));

        $totalPaise = isset($data['total_value_paise'])
            ? (int) $data['total_value_paise']
            : $computedTotalPaise;

        $section = [
            'title' => 'Chronological Voucher Register',
            'columns' => [
                ['label' => 'Date', 'align' => 'left'],
                ['label' => 'Voucher No', 'align' => 'left'],
                ['label' => 'Type', 'align' => 'left'],
                ['label' => 'Party', 'align' => 'left'],
                ['label' => 'Status', 'align' => 'left'],
                ['label' => 'Amount', 'align' => 'right'],
            ],
            'rows' => $tableRows,
            'footer' => ['Total', '', '', '', '', PaiseFormatter::formatInr($totalPaise)],
        ];

        if ($totalEntries > count($tableRows)) {
            $section['notice'] = [
                'message' => tally_t('tally_sync::app.reports.showing-latest-rows', [
                    'shown' => number_format(count($tableRows)),
                    'total' => number_format($totalEntries),
                ]),
                'export_url' => $options['export_urls']['csv'] ?? null,
                'export_label' => tally_t('tally_sync::app.common.export-csv'),
                'show_all_url' => $options['show_all_url'] ?? null,
                'show_all_label' => tally_t('tally_sync::app.reports.show-all-rows', [
                    'total' => number_format($totalEntries),
                ]),
            ];
        }

        return [
            'title' => $title,
            'layout' => 'table',
            'metadata' => [],
            'summary_cards' => [
                ['label' => 'Total Entries', 'value' => number_format($totalEntries)],
                ['label' => 'Total Value', 'value' => PaiseFormatter::formatInr($totalPaise)],
            ],
            'sections' => [$section],
        ];
    }

    /**
     * Normalize Cash & Bank ledger summary rows into a structured table.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function normalizeCashBank(string $title, array $data): array
    {
        $rows = is_array($data['rows'] ?? null) ? $data['rows'] : [];

        $tableRows = [];

        $netPaise = 0;

        foreach ($rows as $row) {
            $r = (array) $row;

            $closingPaise = PaiseFormatter::fromDecimal((string) ($r['closing_balance'] ?? '0'));

            $netPaise += $closingPaise;

            $tableRows[] = [
                'cells' => [
                    (string) ($r['name'] ?? ''),
                    (string) ($r['parent_group'] ?? ''),
                    SignPresenter::presentFromDecimal((string) ($r['opening_balance'] ?? '0')),
                    SignPresenter::presentFromPaise($closingPaise),
                ],
                'indent' => 0,
                'is_total' => false,
            ];
        }

        return [
            'title' => $title,
            'layout' => 'table',
            'metadata' => [],
            'summary_cards' => [
                ['label' => 'Cash & Bank Ledgers', 'value' => (string) count($tableRows)],
                ['label' => 'Net Closing Balance', 'value' => SignPresenter::presentFromPaise($netPaise)],
            ],
            'sections' => [
                [
                    'title' => 'Cash-in-Hand & Bank Accounts',
                    'columns' => [
                        ['label' => 'Ledger', 'align' => 'left'],
                        ['label' => 'Group', 'align' => 'left'],
                        ['label' => 'Opening Balance', 'align' => 'right'],
                        ['label' => 'Closing Balance', 'align' => 'right'],
                    ],
                    'rows' => $tableRows,
                    'footer' => ['Net Total', '', '', SignPresenter::presentFromPaise($netPaise)],
                ],
            ],
        ];
    }

    /**
     * Normalize Direct & Indirect Expenses breakdown into summary cards and table.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function normalizeExpenses(string $title, array $data): array
    {
        $items = is_array($data['items'] ?? null) ? $data['items'] : [];

        $tableRows = [];

        foreach ($items as $item) {
            $tableRows[] = [
                'cells' => [
                    (string) ($item['ledger_name'] ?? ''),
                    (string) ($item['parent_group'] ?? ''),
                    strtoupper((string) ($item['classification'] ?? 'indirect')),
                    PaiseFormatter::formatInr((int) ($item['amount_paise'] ?? 0)),
                ],
                'indent' => 0,
                'is_total' => false,
            ];
        }

        return [
            'title' => $title,
            'layout' => 'table',
            'metadata' => [],
            'summary_cards' => [
                ['label' => 'Direct Expenses', 'value' => PaiseFormatter::formatInr((int) ($data['direct_paise'] ?? 0))],
                ['label' => 'Indirect Expenses', 'value' => PaiseFormatter::formatInr((int) ($data['indirect_paise'] ?? 0))],
                ['label' => 'Total Expenses', 'value' => PaiseFormatter::formatInr((int) ($data['total_paise'] ?? 0))],
            ],
            'sections' => [
                [
                    'title' => 'Expense Ledger Breakdown',
                    'columns' => [
                        ['label' => 'Ledger', 'align' => 'left'],
                        ['label' => 'Group', 'align' => 'left'],
                        ['label' => 'Classification', 'align' => 'left'],
                        ['label' => 'Amount', 'align' => 'right'],
                    ],
                    'rows' => $tableRows,
                    'footer' => ['Total Expenses', '', '', PaiseFormatter::formatInr((int) ($data['total_paise'] ?? 0))],
                ],
            ],
        ];
    }

    /**
     * Normalize multi-axis Voucher Register rows into a structured table.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function normalizeVoucherRegister(string $title, array $data): array
    {
        $rows = is_array($data['rows'] ?? null) ? $data['rows'] : [];

        $voucherType = strtoupper(str_replace('_', ' ', (string) ($data['voucher_type'] ?? 'sales')));

        $axis = strtoupper(str_replace('_', ' ', (string) ($data['axis'] ?? 'party')));

        $hasQty = in_array((string) ($data['axis'] ?? ''), ['item', 'stock_group'], true);

        $tableRows = [];

        $totalEntries = 0;

        $totalPaise = 0;

        foreach ($rows as $row) {
            $count = (int) ($row['entry_count'] ?? 0);

            $totalEntries += $count;

            $totalPaise += abs(PaiseFormatter::fromDecimal((string) ($row['raw_amount'] ?? '0')));

            $cells = [
                (string) ($row['label'] ?? ''),
                (string) $count,
            ];

            if ($hasQty) {
                $cells[] = rtrim(rtrim((string) ($row['total_qty'] ?? '0'), '0'), '.');
            }

            $cells[] = (string) ($row['total_amount'] ?? '₹0.00');

            $tableRows[] = [
                'cells' => $cells,
                'indent' => 0,
                'is_total' => false,
            ];
        }

        $columns = [
            ['label' => 'Dimension', 'align' => 'left'],
            ['label' => 'Entries', 'align' => 'right'],
        ];

        $footer = ['Total', (string) $totalEntries];

        if ($hasQty) {
            $columns[] = ['label' => 'Total Qty', 'align' => 'right'];
            $footer[] = '';
        }

        $columns[] = ['label' => 'Total Amount', 'align' => 'right'];
        $footer[] = PaiseFormatter::formatInr($totalPaise);

        return [
            'title' => "{$voucherType} Register — By {$axis}",
            'layout' => 'table',
            'metadata' => [],
            'summary_cards' => [
                ['label' => 'Groups / Dimensions', 'value' => (string) count($tableRows)],
                ['label' => 'Total Entries', 'value' => (string) $totalEntries],
                ['label' => 'Total Value', 'value' => PaiseFormatter::formatInr($totalPaise)],
            ],
            'sections' => [
                [
                    'title' => "{$voucherType} Summary ({$axis})",
                    'columns' => $columns,
                    'rows' => $tableRows,
                    'footer' => $footer,
                ],
            ],
        ];
    }

    /**
     * Normalize GSTR-1, GSTR-2, GSTR-3B, and HSN Summary into clean compliance tables.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    protected function normalizeGstSummary(string $title, array $data, array $options = []): array
    {
        $gstr1 = is_array($data['gstr1'] ?? null) ? $data['gstr1'] : ['b2b' => [], 'b2c' => [], 'totals' => []];

        $gstr2 = is_array($data['gstr2'] ?? null) ? $data['gstr2'] : ['b2b' => [], 'b2c' => [], 'totals' => []];

        $gstr3b = is_array($data['gstr3b'] ?? null) ? $data['gstr3b'] : [];

        $hsn = is_array($data['hsn_summary'] ?? null) ? $data['hsn_summary'] : [];

        $invoiceLimit = isset($options['gst_invoice_limit'])
            ? max(1, (int) $options['gst_invoice_limit'])
            : null;

        $hsnLimit = isset($options['gst_hsn_limit'])
            ? max(1, (int) $options['gst_hsn_limit'])
            : null;

        $gstr3bRows = [
            [
                'cells' => [
                    'CGST',
                    PaiseFormatter::formatInr((int) ($gstr3b['output_cgst_paise'] ?? 0)),
                    PaiseFormatter::formatInr((int) ($gstr3b['input_cgst_paise'] ?? 0)),
                    PaiseFormatter::formatInr((int) ($gstr3b['net_cgst_payable_paise'] ?? 0)),
                ],
                'indent' => 0,
                'is_total' => false,
            ],
            [
                'cells' => [
                    'SGST',
                    PaiseFormatter::formatInr((int) ($gstr3b['output_sgst_paise'] ?? 0)),
                    PaiseFormatter::formatInr((int) ($gstr3b['input_sgst_paise'] ?? 0)),
                    PaiseFormatter::formatInr((int) ($gstr3b['net_sgst_payable_paise'] ?? 0)),
                ],
                'indent' => 0,
                'is_total' => false,
            ],
            [
                'cells' => [
                    'IGST',
                    PaiseFormatter::formatInr((int) ($gstr3b['output_igst_paise'] ?? 0)),
                    PaiseFormatter::formatInr((int) ($gstr3b['input_igst_paise'] ?? 0)),
                    PaiseFormatter::formatInr((int) ($gstr3b['net_igst_payable_paise'] ?? 0)),
                ],
                'indent' => 0,
                'is_total' => false,
            ],
        ];

        $gstr1Slice = $this->buildGstInvoiceRows($gstr1, $invoiceLimit);

        $gstr2Slice = $this->buildGstInvoiceRows($gstr2, $invoiceLimit);

        $hsnTotalCount = count($hsn);

        $hsnDisplaySource = $hsn;

        $hsnTruncated = $hsnLimit !== null
            && $hsnTotalCount > $hsnLimit;

        if ($hsnTruncated) {
            usort(
                $hsnDisplaySource,
                static fn (array $a, array $b): int => abs((int) ($b['taxable_paise'] ?? 0)) <=> abs((int) ($a['taxable_paise'] ?? 0))
            );

            $hsnDisplaySource = array_slice($hsnDisplaySource, 0, $hsnLimit);
        }

        $hsnRows = [];

        foreach ($hsnDisplaySource as $row) {
            $hsnRows[] = [
                'cells' => [
                    (string) ($row['hsn_code'] ?? ''),
                    (string) ($row['uqc'] ?? 'NOS'),
                    (string) ($row['gst_rate'] ?? '0.00').'%',
                    rtrim(rtrim((string) ($row['total_qty'] ?? '0'), '0'), '.'),
                    PaiseFormatter::formatInr((int) ($row['taxable_paise'] ?? 0)),
                    PaiseFormatter::formatInr((int) ($row['estimated_tax_paise'] ?? 0)),
                ],
                'indent' => 0,
                'is_total' => false,
            ];
        }

        $invoiceColumns = [
            ['label' => 'Bucket', 'align' => 'left'],
            ['label' => 'Voucher No', 'align' => 'left'],
            ['label' => 'Date', 'align' => 'left'],
            ['label' => 'Party', 'align' => 'left'],
            ['label' => 'GSTIN', 'align' => 'left'],
            ['label' => 'Taxable', 'align' => 'right'],
            ['label' => 'CGST', 'align' => 'right'],
            ['label' => 'SGST', 'align' => 'right'],
            ['label' => 'IGST', 'align' => 'right'],
            ['label' => 'Total', 'align' => 'right'],
        ];

        $gstr1Section = [
            'title' => 'GSTR-1 Outward Supplies (B2B & B2C)',
            'columns' => $invoiceColumns,
            'rows' => $gstr1Slice['rows'],
        ];

        if ($gstr1Slice['truncated']) {
            $gstr1Section['notice'] = [
                'message' => tally_t('tally_sync::app.reports.showing-latest-invoices', [
                    'shown' => number_format($gstr1Slice['shown_count']),
                    'total' => number_format($gstr1Slice['total_count']),
                    'export' => 'GSTR-1 CSV',
                ]),
                'export_url' => $options['export_urls']['gstr1'] ?? null,
                'export_label' => 'GSTR-1 CSV',
                'show_all_url' => $options['show_all_url'] ?? null,
                'show_all_label' => tally_t('tally_sync::app.reports.show-all-rows', [
                    'total' => number_format($gstr1Slice['total_count']),
                ]),
            ];
        }

        $gstr2Section = [
            'title' => 'GSTR-2 Inward Supplies (ITC)',
            'columns' => $invoiceColumns,
            'rows' => $gstr2Slice['rows'],
        ];

        if ($gstr2Slice['truncated']) {
            $gstr2Section['notice'] = [
                'message' => tally_t('tally_sync::app.reports.showing-latest-invoices', [
                    'shown' => number_format($gstr2Slice['shown_count']),
                    'total' => number_format($gstr2Slice['total_count']),
                    'export' => 'GSTR-2 CSV',
                ]),
                'export_url' => $options['export_urls']['gstr2'] ?? null,
                'export_label' => 'GSTR-2 CSV',
                'show_all_url' => $options['show_all_url'] ?? null,
                'show_all_label' => tally_t('tally_sync::app.reports.show-all-rows', [
                    'total' => number_format($gstr2Slice['total_count']),
                ]),
            ];
        }

        $hsnSection = [
            'title' => 'HSN / SAC Summary',
            'columns' => [
                ['label' => 'HSN', 'align' => 'left'],
                ['label' => 'UQC', 'align' => 'left'],
                ['label' => 'GST %', 'align' => 'right'],
                ['label' => 'Total Qty', 'align' => 'right'],
                ['label' => 'Taxable Value', 'align' => 'right'],
                ['label' => 'Est. Tax', 'align' => 'right'],
            ],
            'rows' => $hsnRows,
        ];

        if ($hsnTruncated) {
            $hsnSection['notice'] = [
                'message' => tally_t('tally_sync::app.reports.showing-top-hsn', [
                    'shown' => number_format(count($hsnRows)),
                    'total' => number_format($hsnTotalCount),
                ]),
                'export_url' => $options['export_urls']['hsn'] ?? null,
                'export_label' => 'HSN CSV',
                'show_all_url' => $options['show_all_url'] ?? null,
                'show_all_label' => tally_t('tally_sync::app.reports.show-all-rows', [
                    'total' => number_format($hsnTotalCount),
                ]),
            ];
        }

        return [
            'title' => $title,
            'layout' => 'table',
            'metadata' => [],
            'summary_cards' => [
                ['label' => 'GSTR-1 Output Tax', 'value' => PaiseFormatter::formatInr((int) ($gstr1['totals']['tax_paise'] ?? 0))],
                ['label' => 'GSTR-2 Input ITC', 'value' => PaiseFormatter::formatInr((int) ($gstr2['totals']['tax_paise'] ?? 0))],
                ['label' => 'GSTR-3B Net Payable', 'value' => PaiseFormatter::formatInr((int) ($gstr3b['net_total_payable_paise'] ?? 0))],
                ['label' => 'HSN Lines', 'value' => (string) $hsnTotalCount],
            ],
            'sections' => [
                [
                    'title' => 'GSTR-3B Net Tax Liability',
                    'columns' => [
                        ['label' => 'Tax Head', 'align' => 'left'],
                        ['label' => 'Output Tax (GSTR-1)', 'align' => 'right'],
                        ['label' => 'Input ITC (GSTR-2)', 'align' => 'right'],
                        ['label' => 'Net Payable', 'align' => 'right'],
                    ],
                    'rows' => $gstr3bRows,
                    'footer' => [
                        'Total',
                        PaiseFormatter::formatInr((int) ($gstr1['totals']['tax_paise'] ?? 0)),
                        PaiseFormatter::formatInr((int) ($gstr2['totals']['tax_paise'] ?? 0)),
                        PaiseFormatter::formatInr((int) ($gstr3b['net_total_payable_paise'] ?? 0)),
                    ],
                ],
                $gstr1Section,
                $gstr2Section,
                $hsnSection,
            ],
        ];
    }

    /**
     * Normalize Monthly Business Report payload into structured summary tables.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function normalizeMonthlySummary(string $title, array $data): array
    {
        $kpis = is_array($data['kpis'] ?? null) ? $data['kpis'] : [];

        $kpiRows = [];

        foreach ([
            'sales' => 'Sales',
            'purchase' => 'Purchases',
            'receipts' => 'Receipts',
            'payments' => 'Payments',
            'receivables' => 'Receivables',
            'payables' => 'Payables',
            'cash_bank' => 'Cash & Bank',
            'expenses' => 'Expenses',
        ] as $key => $label) {
            $kpiRows[] = [
                'cells' => [
                    $label,
                    (string) ($kpis[$key]['count'] ?? '—'),
                    (string) ($kpis[$key]['formatted'] ?? '₹0.00'),
                ],
                'indent' => 0,
                'is_total' => false,
            ];
        }

        $topCustomerRows = [];

        foreach ((array) ($data['top_customers'] ?? []) as $customer) {
            $topCustomerRows[] = [
                'cells' => [
                    (string) ($customer['party_name'] ?? ''),
                    (string) ($customer['voucher_count'] ?? 0),
                    PaiseFormatter::formatInr((int) ($customer['total_amount_paise'] ?? 0)),
                ],
                'indent' => 0,
                'is_total' => false,
            ];
        }

        return [
            'title' => $title,
            'layout' => 'table',
            'metadata' => [],
            'summary_cards' => [
                ['label' => 'Sales', 'value' => (string) ($kpis['sales']['formatted'] ?? '₹0.00')],
                ['label' => 'Receipts', 'value' => (string) ($kpis['receipts']['formatted'] ?? '₹0.00')],
                ['label' => 'Purchases', 'value' => (string) ($kpis['purchase']['formatted'] ?? '₹0.00')],
                ['label' => 'Receivables', 'value' => (string) ($kpis['receivables']['formatted'] ?? '₹0.00')],
            ],
            'sections' => [
                [
                    'title' => 'Key Performance Indicators',
                    'columns' => [
                        ['label' => 'Metric', 'align' => 'left'],
                        ['label' => 'Entries / Count', 'align' => 'right'],
                        ['label' => 'Amount', 'align' => 'right'],
                    ],
                    'rows' => $kpiRows,
                ],
                [
                    'title' => 'Top Customers',
                    'columns' => [
                        ['label' => 'Customer', 'align' => 'left'],
                        ['label' => 'Invoices', 'align' => 'right'],
                        ['label' => 'Sales Value', 'align' => 'right'],
                    ],
                    'rows' => $topCustomerRows,
                ],
            ],
        ];
    }

    /**
     * Normalize grouped Balance Sheet liability and asset dictionaries into a T-account layout.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    protected function normalizeBalanceSheetSummary(string $title, array $payload, array $metadata): array
    {
        $liabilitiesRaw = is_array($payload['liabilities'] ?? null) ? $payload['liabilities'] : [];

        $assetsRaw = is_array($payload['assets'] ?? null) ? $payload['assets'] : [];

        $leftRows = [];

        $leftSum = 0;

        $explicitLeftTotal = null;

        foreach ($liabilitiesRaw as $key => $value) {
            $keyStr = (string) $key;

            $paise = $this->extractOptionalPaise($value);

            if ($paise === null) {
                continue;
            }

            if ($keyStr === 'total_liabilities_paise') {
                $explicitLeftTotal = abs($paise);

                continue;
            }

            $label = ucwords(str_replace(['_paise', '_'], ['', ' '], $keyStr));

            $leftSum += abs($paise);

            $leftRows[] = [
                'name' => $label,
                'sub_amount' => '',
                'main_amount' => PaiseFormatter::formatInr(abs($paise)),
                'indent' => 0,
                'is_total' => str_contains(strtolower($label), 'profit'),
            ];
        }

        $rightRows = [];

        $rightSum = 0;

        $explicitRightTotal = null;

        foreach ($assetsRaw as $key => $value) {
            $keyStr = (string) $key;

            $paise = $this->extractOptionalPaise($value);

            if ($paise === null) {
                continue;
            }

            if ($keyStr === 'total_assets_paise') {
                $explicitRightTotal = abs($paise);

                continue;
            }

            $label = ucwords(str_replace(['_paise', '_'], ['', ' '], $keyStr));

            $rightSum += abs($paise);

            $rightRows[] = [
                'name' => $label,
                'sub_amount' => '',
                'main_amount' => PaiseFormatter::formatInr(abs($paise)),
                'indent' => 0,
                'is_total' => false,
            ];
        }

        if (
            $leftRows === []
            && $rightRows === []
        ) {
            return $this->normalizeKeyValueFallback($title, $payload, $metadata);
        }

        $leftTotal = $explicitLeftTotal ?? $leftSum;

        $rightTotal = $explicitRightTotal ?? $rightSum;

        $diffPaise = (int) ($payload['difference_paise'] ?? ($leftTotal - $rightTotal));

        return [
            'title' => $title,
            'layout' => 't_account',
            'metadata' => $metadata,
            'summary_cards' => [
                ['label' => 'Liabilities & Capital', 'value' => PaiseFormatter::formatInr($leftTotal)],
                ['label' => 'Assets', 'value' => PaiseFormatter::formatInr($rightTotal)],
                ['label' => 'Difference', 'value' => PaiseFormatter::formatInr(abs($diffPaise))],
            ],
            'left_section' => [
                'title' => 'Liabilities & Capital',
                'rows' => $leftRows,
                'total' => PaiseFormatter::formatInr($leftTotal),
            ],
            'right_section' => [
                'title' => 'Assets',
                'rows' => $rightRows,
                'total' => PaiseFormatter::formatInr($rightTotal),
            ],
            'sections' => [],
        ];
    }

    /**
     * Normalize flat Profit & Loss summary paise metrics into a two-sided T-account statement.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    protected function normalizeProfitAndLossSummary(string $title, array $payload, array $metadata): array
    {
        $debitKeys = [
            'opening_stock_paise' => 'Opening Stock',
            'purchase_accounts_paise' => 'Purchase Accounts',
            'direct_expenses_paise' => 'Direct Expenses',
            'indirect_expenses_paise' => 'Indirect Expenses',
            'net_profit_paise' => 'Net Profit',
        ];

        $creditKeys = [
            'sales_accounts_paise' => 'Sales Accounts',
            'gross_sales_paise' => 'Gross Sales',
            'closing_stock_paise' => 'Closing Stock',
            'direct_incomes_paise' => 'Direct Incomes',
            'indirect_incomes_paise' => 'Indirect Incomes',
            'net_loss_paise' => 'Net Loss',
        ];

        $leftRows = [];

        $leftTotal = 0;

        foreach ($debitKeys as $key => $label) {
            if (! array_key_exists($key, $payload)) {
                continue;
            }

            $paise = $this->extractOptionalPaise($payload[$key]);

            if ($paise === null) {
                continue;
            }

            $leftTotal += abs($paise);

            $leftRows[] = [
                'name' => $label,
                'sub_amount' => '',
                'main_amount' => PaiseFormatter::formatInr(abs($paise)),
                'indent' => 0,
                'is_total' => $key === 'net_profit_paise',
            ];
        }

        $rightRows = [];

        $rightTotal = 0;

        foreach ($creditKeys as $key => $label) {
            if (! array_key_exists($key, $payload)) {
                continue;
            }

            $paise = $this->extractOptionalPaise($payload[$key]);

            if ($paise === null) {
                continue;
            }

            $rightTotal += abs($paise);

            $rightRows[] = [
                'name' => $label,
                'sub_amount' => '',
                'main_amount' => PaiseFormatter::formatInr(abs($paise)),
                'indent' => 0,
                'is_total' => $key === 'net_loss_paise',
            ];
        }

        if (
            $leftRows === []
            || $rightRows === []
        ) {
            return $this->normalizeKeyValueFallback($title, $payload, $metadata);
        }

        $summaryCards = [
            ['label' => 'Expenses & Debit Side', 'value' => PaiseFormatter::formatInr($leftTotal)],
            ['label' => 'Income & Credit Side', 'value' => PaiseFormatter::formatInr($rightTotal)],
        ];

        if (array_key_exists('gross_profit_paise', $payload)) {
            $grossProfit = $this->extractOptionalPaise($payload['gross_profit_paise']) ?? 0;

            $summaryCards[] = ['label' => 'Gross Profit', 'value' => PaiseFormatter::formatInr(abs($grossProfit))];
        }

        if (array_key_exists('net_profit_paise', $payload)) {
            $netProfit = $this->extractOptionalPaise($payload['net_profit_paise']) ?? 0;

            $summaryCards[] = ['label' => 'Net Profit', 'value' => PaiseFormatter::formatInr(abs($netProfit))];
        }

        return [
            'title' => $title,
            'layout' => 't_account',
            'metadata' => $metadata,
            'summary_cards' => $summaryCards,
            'left_section' => [
                'title' => 'Expenses / Debit',
                'rows' => $leftRows,
                'total' => PaiseFormatter::formatInr($leftTotal),
            ],
            'right_section' => [
                'title' => 'Income / Credit',
                'rows' => $rightRows,
                'total' => PaiseFormatter::formatInr($rightTotal),
            ],
            'sections' => [],
        ];
    }

    /**
     * Normalize group-level Trial Balance snapshot payloads into a structured Debit/Credit table.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    protected function normalizeTrialBalanceGroups(string $title, array $payload, array $metadata): array
    {
        $groups = is_array($payload['groups'] ?? null) ? $payload['groups'] : [];

        $tableRows = [];

        $sumDebit = 0;

        $sumCredit = 0;

        foreach ($groups as $group) {
            if (! is_array($group)) {
                continue;
            }

            $debit = abs((int) ($group['debit_paise'] ?? 0));

            $credit = abs((int) ($group['credit_paise'] ?? 0));

            $sumDebit += $debit;

            $sumCredit += $credit;

            $tableRows[] = [
                'cells' => [
                    (string) ($group['name'] ?? ''),
                    $debit > 0 ? PaiseFormatter::formatInr($debit) : '—',
                    $credit > 0 ? PaiseFormatter::formatInr($credit) : '—',
                ],
                'indent' => 0,
                'is_total' => false,
            ];
        }

        $totalDebit = abs((int) ($payload['total_debit_paise'] ?? $payload['total_debits_paise'] ?? $sumDebit));

        $totalCredit = abs((int) ($payload['total_credit_paise'] ?? $payload['total_credits_paise'] ?? $sumCredit));

        $diffPaise = (int) ($payload['difference_paise'] ?? ($totalDebit - $totalCredit));

        return [
            'title' => $title,
            'layout' => 'table',
            'metadata' => $metadata,
            'summary_cards' => [
                ['label' => 'Account Groups', 'value' => (string) count($tableRows)],
                ['label' => 'Total Debit', 'value' => PaiseFormatter::formatInr($totalDebit)],
                ['label' => 'Total Credit', 'value' => PaiseFormatter::formatInr($totalCredit)],
                ['label' => 'Difference', 'value' => PaiseFormatter::formatInr(abs($diffPaise))],
            ],
            'sections' => [
                [
                    'title' => 'Group-wise Trial Balance',
                    'columns' => [
                        ['label' => 'Account Group', 'align' => 'left'],
                        ['label' => 'Debit', 'align' => 'right'],
                        ['label' => 'Credit', 'align' => 'right'],
                    ],
                    'rows' => $tableRows,
                    'footer' => [
                        'Totals',
                        PaiseFormatter::formatInr($totalDebit),
                        PaiseFormatter::formatInr($totalCredit),
                    ],
                ],
            ],
        ];
    }

    /**
     * Normalize group-level Stock Summary snapshot payloads into a structured inventory table.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    protected function normalizeStockSummaryGroups(string $title, array $payload, array $metadata): array
    {
        $groups = is_array($payload['groups'] ?? null) ? $payload['groups'] : [];

        $tableRows = [];

        $sumQty = 0.0;

        $sumValuePaise = 0;

        foreach ($groups as $group) {
            if (! is_array($group)) {
                continue;
            }

            $qty = (float) ($group['qty'] ?? $group['closing_qty'] ?? 0);

            $valuePaise = $this->extractOptionalPaise($group['value_paise'] ?? $group['closing_value'] ?? null) ?? 0;

            $sumQty += $qty;

            $sumValuePaise += abs($valuePaise);

            $tableRows[] = [
                'cells' => [
                    (string) ($group['name'] ?? ''),
                    rtrim(rtrim(number_format($qty, 4, '.', ''), '0'), '.') ?: '0',
                    PaiseFormatter::formatInr(abs($valuePaise)),
                ],
                'indent' => 0,
                'is_total' => false,
            ];
        }

        $totalValuePaise = abs((int) ($payload['total_closing_value_paise'] ?? $sumValuePaise));

        $summaryCards = [];

        if (isset($payload['total_items'])) {
            $summaryCards[] = ['label' => 'Total Items', 'value' => (string) $payload['total_items']];
        }

        if (isset($payload['low_stock_items'])) {
            $summaryCards[] = ['label' => 'Low Stock Items', 'value' => (string) $payload['low_stock_items']];
        }

        if (isset($payload['negative_stock_items'])) {
            $summaryCards[] = ['label' => 'Negative Stock', 'value' => (string) $payload['negative_stock_items']];
        }

        $summaryCards[] = ['label' => 'Total Stock Value', 'value' => PaiseFormatter::formatInr($totalValuePaise)];

        return [
            'title' => $title,
            'layout' => 'table',
            'metadata' => $metadata,
            'summary_cards' => $summaryCards,
            'sections' => [
                [
                    'title' => 'Stock Group Summary',
                    'columns' => [
                        ['label' => 'Stock Group', 'align' => 'left'],
                        ['label' => 'Closing Qty', 'align' => 'right'],
                        ['label' => 'Closing Value', 'align' => 'right'],
                    ],
                    'rows' => $tableRows,
                    'footer' => [
                        'Total',
                        rtrim(rtrim(number_format($sumQty, 4, '.', ''), '0'), '.') ?: '0',
                        PaiseFormatter::formatInr($totalValuePaise),
                    ],
                ],
            ],
        ];
    }

    /**
     * Format flat key-value snapshot maps into a clean structured Particulars / Value table.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    protected function normalizeKeyValueFallback(string $title, array $payload, array $metadata): array
    {
        $rows = [];

        $cards = [];

        foreach ($payload as $key => $value) {
            if ($key === 'report_type') {
                continue;
            }

            $keyStr = (string) $key;

            $label = ucwords(str_replace(['_paise', '_'], ['', ' '], $keyStr));

            if (
                str_ends_with($keyStr, '_paise')
                && is_numeric($value)
            ) {
                $display = PaiseFormatter::formatInr((int) $value);
            } elseif (is_bool($value)) {
                $display = $value ? 'Yes' : 'No';
            } elseif (is_scalar($value)) {
                $display = (string) $value;
            } elseif (is_array($value)) {
                $display = count($value).' item(s)';
            } else {
                $display = '—';
            }

            $rows[] = [
                'cells' => [$label, $display],
                'indent' => 0,
                'is_total' => str_contains(strtolower($label), 'net') || str_contains(strtolower($label), 'total'),
            ];

            if (count($cards) < 4) {
                $cards[] = ['label' => $label, 'value' => $display];
            }
        }

        return [
            'title' => $title,
            'layout' => $rows === [] ? 'empty' : 'table',
            'metadata' => $metadata,
            'summary_cards' => $cards,
            'sections' => $rows === [] ? [] : [
                [
                    'title' => $title,
                    'columns' => [
                        ['label' => 'Particulars', 'align' => 'left'],
                        ['label' => 'Amount / Value', 'align' => 'right'],
                    ],
                    'rows' => $rows,
                ],
            ],
        ];
    }

    /**
     * Build formatted invoice table rows for GSTR-1 or GSTR-2 sections with optional latest-N cap.
     *
     * @param  array<string, mixed>  $bucket
     * @return array{rows: array<int, array<string, mixed>>, total_count: int, shown_count: int, truncated: bool}
     */
    protected function buildGstInvoiceRows(array $bucket, ?int $limit = null): array
    {
        $entries = [];

        foreach (['b2b', 'b2c'] as $group) {
            foreach ((array) ($bucket[$group] ?? []) as $entry) {
                $entries[] = [
                    'group' => strtoupper($group),
                    'entry' => $entry,
                ];
            }
        }

        $totalCount = count($entries);

        $truncated = $limit !== null
            && $totalCount > $limit;

        if ($truncated) {
            usort($entries, static function (array $a, array $b): int {
                $dateCmp = strcmp(
                    (string) ($b['entry']['voucher_date'] ?? ''),
                    (string) ($a['entry']['voucher_date'] ?? '')
                );

                if ($dateCmp !== 0) {
                    return $dateCmp;
                }

                return (int) ($b['entry']['voucher_id'] ?? 0) <=> (int) ($a['entry']['voucher_id'] ?? 0);
            });

            $entries = array_slice($entries, 0, $limit);
        }

        $rows = [];

        foreach ($entries as $item) {
            $entry = $item['entry'];

            $rows[] = [
                'cells' => [
                    $item['group'],
                    (string) ($entry['voucher_number'] ?? ''),
                    (string) ($entry['voucher_date'] ?? ''),
                    (string) ($entry['party_name'] ?? ''),
                    (string) ($entry['party_gstin'] ?? 'URP'),
                    PaiseFormatter::formatInr((int) ($entry['taxable_paise'] ?? 0)),
                    PaiseFormatter::formatInr((int) ($entry['cgst_paise'] ?? 0)),
                    PaiseFormatter::formatInr((int) ($entry['sgst_paise'] ?? 0)),
                    PaiseFormatter::formatInr((int) ($entry['igst_paise'] ?? 0)),
                    PaiseFormatter::formatInr((int) ($entry['total_paise'] ?? 0)),
                ],
                'indent' => 0,
                'is_total' => false,
            ];
        }

        return [
            'rows' => $rows,
            'total_count' => $totalCount,
            'shown_count' => count($rows),
            'truncated' => $truncated,
        ];
    }

    /**
     * Classify a P&L or Balance Sheet statement row onto the left or right T-account column.
     */
    protected function classifyDualStatementSide(string $reportType, string $name, int $effectivePaise): string
    {
        $lower = strtolower(trim($name));

        if ($reportType === 'balance_sheet') {
            foreach (self::BALANCE_SHEET_LIABILITY_TERMS as $term) {
                if (str_contains($lower, $term)) {
                    return 'left';
                }
            }

            if (
                str_contains($lower, 'asset')
                || str_contains($lower, 'investment')
                || str_contains($lower, 'debtor')
                || str_contains($lower, 'cash')
                || str_contains($lower, 'bank')
                || str_contains($lower, 'stock')
            ) {
                return 'right';
            }

            return $effectivePaise >= 0 ? 'left' : 'right';
        }

        foreach (self::PNL_EXPENSE_TERMS as $term) {
            if (str_contains($lower, $term)) {
                return 'left';
            }
        }

        if (
            str_contains($lower, 'sales')
            || str_contains($lower, 'income')
            || str_contains($lower, 'closing stock')
            || str_contains($lower, 'nett loss')
            || str_contains($lower, 'net loss')
            || str_contains($lower, 'gross profit b/f')
        ) {
            return 'right';
        }

        return $effectivePaise < 0 ? 'left' : 'right';
    }

    /**
     * Extract an integer paise value from an OptionalPaise object or scalar amount representation.
     */
    protected function extractOptionalPaise(mixed $value): ?int
    {
        if (is_array($value)) {
            if (
                array_key_exists('present', $value)
                && ! (bool) $value['present']
            ) {
                return null;
            }

            if (array_key_exists('paise', $value)) {
                return (int) $value['paise'];
            }

            if (array_key_exists('value', $value)) {
                return (int) $value['value'];
            }

            return null;
        }

        if (is_int($value)) {
            return $value;
        }

        if (
            is_string($value)
            && trim($value) !== ''
            && is_numeric(str_replace(',', '', trim($value)))
        ) {
            return PaiseFormatter::fromDecimal($value);
        }

        if (is_float($value)) {
            return PaiseFormatter::fromDecimal($value);
        }

        return null;
    }
}
