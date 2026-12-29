<?php

namespace OpenTally\BagistoTallySync\Http\Controllers\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Models\TallyLedger;
use OpenTally\BagistoTallySync\Models\TallyQuotation;
use OpenTally\BagistoTallySync\Models\TallyVoucher;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyRepository;
use OpenTally\BagistoTallySync\Repositories\TallyLedgerRepository;
use OpenTally\BagistoTallySync\Repositories\TallyQuotationRepository;
use OpenTally\BagistoTallySync\Repositories\TallyVoucherRepository;
use OpenTally\BagistoTallySync\Services\AnalyticsService;
use OpenTally\BagistoTallySync\Services\PdfRendererService;
use OpenTally\BagistoTallySync\Support\TallyLocale;

class PublicPdfController extends Controller
{
    /**
     * Map user-facing invoice template aliases onto PdfRendererService keys.
     *
     * @var array<string, string>
     */
    protected const TEMPLATE_ALIASES = [
        'tally_classic' => 'classic',
        'classic' => 'classic',
        'modern_gst' => 'modern',
        'modern' => 'modern',
        'simple' => 'simple',
    ];

    /**
     * Create a new controller instance.
     */
    public function __construct(
        protected TallyCompanyRepository $companyRepository,
        protected TallyVoucherRepository $voucherRepository,
        protected TallyLedgerRepository $ledgerRepository,
        protected TallyQuotationRepository $quotationRepository,
        protected AnalyticsService $analyticsService,
        protected PdfRendererService $pdfRendererService,
    ) {}

    /**
     * Stream a signed expiring public PDF for a voucher, party ledger statement, or quotation.
     */
    public function show(Request $request, string $type, int $id): Response
    {
        $locale = TallyLocale::normalize((string) $request->query('locale', TallyLocale::ENGLISH));

        $expectedCompanyId = is_numeric($request->query('company_id'))
            ? (int) $request->query('company_id')
            : null;

        if ($type === 'voucher') {
            return $this->serveVoucherPdf($request, $id, $expectedCompanyId, $locale);
        }

        if ($type === 'statement') {
            return $this->serveStatementPdf($request, $id, $expectedCompanyId, $locale);
        }

        if ($type === 'quotation') {
            return $this->serveQuotationPdf($id, $expectedCompanyId, $locale);
        }

        abort(404, 'Unsupported public PDF type.');
    }

    /**
     * Render and stream a signed public invoice or voucher PDF.
     */
    protected function serveVoucherPdf(
        Request $request,
        int $id,
        ?int $expectedCompanyId,
        string $locale,
    ): Response {
        $voucher = $this->voucherRepository
            ->getModel()
            ->newQuery()
            ->where('id', $id)
            ->first();

        if (! $voucher instanceof TallyVoucher) {
            abort(404, 'Voucher not found.');
        }

        if (
            $expectedCompanyId !== null
            && (int) $voucher->tally_company_id !== $expectedCompanyId
        ) {
            abort(404, 'Voucher not found.');
        }

        $company = $this->findCompany((int) $voucher->tally_company_id);

        $rawTemplate = strtolower(trim((string) $request->query('template', 'classic')));

        $template = self::TEMPLATE_ALIASES[$rawTemplate] ?? 'classic';

        $bytes = $this->pdfRendererService->renderInvoicePdf($company, $voucher, $template, $locale);

        $safeNumber = preg_replace('/[^a-zA-Z0-9_-]/', '-', (string) ($voucher->voucher_number ?: $voucher->id));

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="voucher-'.$safeNumber.'.pdf"',
        ]);
    }

    /**
     * Render and stream a signed public party ledger statement PDF with running Dr/Cr balances.
     */
    protected function serveStatementPdf(
        Request $request,
        int $id,
        ?int $expectedCompanyId,
        string $locale,
    ): Response {
        $ledger = $this->ledgerRepository
            ->getModel()
            ->newQuery()
            ->where('id', $id)
            ->first();

        if (! $ledger instanceof TallyLedger) {
            abort(404, 'Party ledger not found.');
        }

        if (
            $expectedCompanyId !== null
            && (int) $ledger->tally_company_id !== $expectedCompanyId
        ) {
            abort(404, 'Party ledger not found.');
        }

        $company = $this->findCompany((int) $ledger->tally_company_id);

        $period = $this->analyticsService->resolveIndianFyRange(
            $request->query('fy'),
            $request->query('from'),
            $request->query('to'),
            null,
            $request->query('period_mode')
        );

        $mode = $request->query('mode') === 'detailed' ? 'detailed' : 'summary';

        $statementData = $this->analyticsService->buildLedgerStatementData(
            $company,
            $ledger,
            $period['from'],
            $period['to'],
            $mode
        );

        $bytes = $this->pdfRendererService->renderLedgerStatementPdf($company, $ledger, $statementData, $locale);

        $safeName = preg_replace('/[^a-zA-Z0-9_-]/', '-', $ledger->name) ?: 'statement';

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="statement-'.$safeName.'.pdf"',
        ]);
    }

    /**
     * Render and stream a signed public quotation PDF.
     */
    protected function serveQuotationPdf(
        int $id,
        ?int $expectedCompanyId,
        string $locale,
    ): Response {
        $quotation = $this->quotationRepository
            ->getModel()
            ->newQuery()
            ->where('id', $id)
            ->first();

        if (! $quotation instanceof TallyQuotation) {
            abort(404, 'Quotation not found.');
        }

        if (
            $expectedCompanyId !== null
            && (int) $quotation->tally_company_id !== $expectedCompanyId
        ) {
            abort(404, 'Quotation not found.');
        }

        $company = $this->findCompany((int) $quotation->tally_company_id);

        $bytes = $this->pdfRendererService->renderQuotationPdf($company, $quotation, $locale);

        $safeNumber = preg_replace('/[^a-zA-Z0-9_-]/', '-', (string) $quotation->quote_number) ?: 'quotation';

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="quotation-'.$safeNumber.'.pdf"',
        ]);
    }

    /**
     * Resolve the owning Tally company or abort 404.
     */
    protected function findCompany(int $companyId): TallyCompany
    {
        $company = $this->companyRepository->find($companyId);

        if (! $company instanceof TallyCompany) {
            abort(404, 'Tally company not found.');
        }

        return $company;
    }
}
