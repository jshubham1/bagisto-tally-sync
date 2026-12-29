<?php

namespace OpenTally\BagistoTallySync\Services;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\View;
use Mpdf\Mpdf;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Models\TallyLedger;
use OpenTally\BagistoTallySync\Models\TallyVoucher;
use OpenTally\BagistoTallySync\Support\PaiseFormatter;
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
     * Render a branded GST invoice PDF with HSN summary and optional dynamic NPCI UPI QR.
     */
    public function renderInvoicePdf(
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

        $resolvedVpa = $upiVpa ?? (is_array($company->settings_json) ? ($company->settings_json['upi_vpa'] ?? null) : null);

        $upiData = $this->buildUpiQrData(
            is_string($resolvedVpa) ? $resolvedVpa : null,
            $company->name,
            $totalPaise,
            'Invoice '.($voucher->voucher_number ?? (string) $voucher->id),
            $voucher->voucher_number
        );

        $hsnRows = $this->summarizeInvoiceHsn($voucher);

        $html = View::make($viewName, [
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
            'formattedTotal' => PaiseFormatter::formatInr($totalPaise),
            'formattedTaxable' => PaiseFormatter::formatInr(abs(PaiseFormatter::fromDecimal((string) $voucher->taxable_amount))),
            'formattedTax' => PaiseFormatter::formatInr(abs(PaiseFormatter::fromDecimal((string) $voucher->tax_amount))),
        ])->render();

        return $this->renderHtmlToPdf($html, $resolvedLocale);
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
}
