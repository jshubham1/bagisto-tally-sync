<?php

namespace OpenTally\BagistoTallySync\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Mail;
use Illuminate\View\View;
use OpenTally\BagistoTallySync\Contracts\TallyNotifierContract;
use OpenTally\BagistoTallySync\DataGrids\QuotationDataGrid;
use OpenTally\BagistoTallySync\Exceptions\OutboxValidationException;
use OpenTally\BagistoTallySync\Http\Requests\ConvertQuotationRequest;
use OpenTally\BagistoTallySync\Http\Requests\StoreQuotationRequest;
use OpenTally\BagistoTallySync\Models\TallyQuotation;
use OpenTally\BagistoTallySync\Repositories\TallyAdminPreferenceRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCommunicationLogRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyUserAccessRepository;
use OpenTally\BagistoTallySync\Repositories\TallyLedgerRepository;
use OpenTally\BagistoTallySync\Repositories\TallyQuotationRepository;
use OpenTally\BagistoTallySync\Repositories\TallyStockItemRepository;
use OpenTally\BagistoTallySync\Services\PdfRendererService;
use OpenTally\BagistoTallySync\Services\QuotationService;
use OpenTally\BagistoTallySync\Services\TallyNotificationMail;
use OpenTally\BagistoTallySync\Support\PaiseFormatter;
use OpenTally\BagistoTallySync\Support\TallyLocale;
use Throwable;

class QuotationController extends TallyAdminController
{
    /**
     * Create a new controller instance.
     */
    public function __construct(
        protected TallyCompanyRepository $companyRepository,
        protected TallyCompanyUserAccessRepository $accessRepository,
        protected TallyAdminPreferenceRepository $preferenceRepository,
        protected TallyQuotationRepository $quotationRepository,
        protected TallyLedgerRepository $ledgerRepository,
        protected TallyStockItemRepository $stockItemRepository,
        protected TallyCommunicationLogRepository $communicationLogRepository,
        protected QuotationService $quotationService,
        protected PdfRendererService $pdfRendererService,
        protected TallyNotifierContract $notifier,
    ) {}

    /**
     * Display the Quotations studio or serve QuotationDataGrid AJAX rows.
     */
    public function index(Request $request): View|JsonResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        if ($request->ajax()) {
            return datagrid(QuotationDataGrid::class)->process();
        }

        $accessible = $this->accessibleCompanies($this->companyRepository, $this->accessRepository);

        $chrome = $this->buildChromeContext($request, $company, $accessible, 'vouchers');

        $quotations = $company
            ? $this->quotationRepository->getModel()->newQuery()
                ->where('tally_company_id', $company->id)
                ->orderByDesc('id')
                ->limit(50)
                ->get()
            : collect();

        $ledgers = $company
            ? $this->ledgerRepository->getModel()->newQuery()
                ->where('tally_company_id', $company->id)
                ->where('primary_group', 'sundry_debtors')
                ->whereNull('deleted_in_tally_at')
                ->orderBy('name')
                ->get(['id', 'tally_guid', 'name', 'mobile', 'gstin'])
            : collect();

        $stockItems = $company
            ? $this->stockItemRepository->getModel()->newQuery()
                ->where('tally_company_id', $company->id)
                ->whereNull('deleted_in_tally_at')
                ->orderBy('name')
                ->get(['id', 'tally_guid', 'name', 'hsn_code', 'base_unit', 'gst_rate', 'standard_price', 'closing_rate'])
            : collect();

        $editingQuotation = null;

        if (
            $company
            && is_numeric($request->input('edit'))
        ) {
            $editId = (int) $request->input('edit');

            $editingQuotation = $quotations->firstWhere('id', $editId)
                ?? $this->quotationRepository->getModel()->newQuery()
                    ->where('tally_company_id', $company->id)
                    ->where('id', $editId)
                    ->first();
        }

        return view('tally_sync::admin.quotations.index', array_merge($chrome, [
            'quotations' => $quotations,
            'editingQuotation' => $editingQuotation,
            'ledgers' => $ledgers,
            'stockItems' => $stockItems,
            'defaultDate' => now('Asia/Kolkata')->format('Y-m-d'),
        ]));
    }

    /**
     * Return a single quotation with its multi-item payload and PDF URLs for editing or inspection.
     */
    public function show(Request $request, int $id): JsonResponse|RedirectResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        $quotation = $this->findCompanyQuotation($company?->id ?? 0, $id);

        if ($request->expectsJson()) {
            return response()->json([
                'quotation' => $quotation,
                'pdf_url' => route('admin.tally_sync.quotations.pdf', $quotation->id),
                'public_pdf_url' => $this->pdfRendererService->signedPublicPdfUrl(
                    'quotation',
                    (int) $quotation->id,
                    (int) $company->id,
                    ['locale' => TallyLocale::code()]
                ),
            ]);
        }

        return redirect()->route('admin.tally_sync.quotations.index', ['edit' => $quotation->id]);
    }

    /**
     * Create a new non-accounting multi-item quotation with exact integer-paise line totals.
     */
    public function store(StoreQuotationRequest $request): JsonResponse|RedirectResponse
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

        try {
            $quotation = $this->quotationService->create(
                $company,
                $request->validated(),
                (int) auth()->guard('admin')->id()
            );
        } catch (OutboxValidationException $exception) {
            if ($request->expectsJson()) {
                return response()->json([
                    'error' => $exception->errorCode,
                    'message' => $exception->getMessage(),
                ], $exception->statusCode);
            }

            return back()->withInput()->with('error', $exception->getMessage());
        }

        $message = tally_t('tally_sync::app.vouchers.quotation-created', ['number' => $quotation->quote_number]);

        if ($request->expectsJson()) {
            return response()->json([
                'quotation' => $quotation,
                'message' => $message,
            ], 201);
        }

        return back()->with('success', $message);
    }

    /**
     * Update an unconverted multi-item quotation and recalculate line and tax totals.
     */
    public function update(StoreQuotationRequest $request, int $id): JsonResponse|RedirectResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        $quotation = $this->findCompanyQuotation($company?->id ?? 0, $id);

        try {
            $updated = $this->quotationService->update($quotation, $request->validated());
        } catch (OutboxValidationException $exception) {
            if ($request->expectsJson()) {
                return response()->json([
                    'error' => $exception->errorCode,
                    'message' => $exception->getMessage(),
                ], $exception->statusCode);
            }

            return back()->with('error', $exception->getMessage());
        }

        $message = tally_t('tally_sync::app.vouchers.quotation-updated', ['number' => $updated->quote_number]);

        if ($request->expectsJson()) {
            return response()->json([
                'quotation' => $updated,
                'message' => $message,
            ]);
        }

        return back()->with('success', $message);
    }

    /**
     * Stream a branded Quotation PDF with multi-item breakdown, HSN summary, and dynamic UPI QR.
     */
    public function pdf(Request $request, int $id): Response
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        $quotation = $this->findCompanyQuotation($company?->id ?? 0, $id);

        $locale = TallyLocale::normalize((string) $request->input('locale', TallyLocale::code()));

        $bytes = $this->pdfRendererService->renderQuotationPdf($company, $quotation, $locale);

        $safeNumber = preg_replace('/[^a-zA-Z0-9_-]/', '-', (string) $quotation->quote_number) ?: 'quotation';

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="quotation-'.$safeNumber.'.pdf"',
        ]);
    }

    /**
     * Share a quotation over WhatsApp or Email with a 72-hour signed public PDF link.
     */
    public function share(Request $request, int $id): JsonResponse|RedirectResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        $quotation = $this->findCompanyQuotation($company?->id ?? 0, $id);

        $channel = in_array($request->input('channel'), ['whatsapp_wa_me', 'whatsapp_cloud', 'email'], true)
            ? (string) $request->input('channel')
            : 'whatsapp_wa_me';

        $locale = TallyLocale::normalize((string) $request->input('locale', TallyLocale::code()));

        $recipient = trim((string) ($request->input('recipient') ?: ($quotation->party_mobile ?? '')));

        $publicPdfUrl = $this->pdfRendererService->signedPublicPdfUrl(
            'quotation',
            (int) $quotation->id,
            (int) $company->id,
            ['locale' => $locale]
        );

        $amountFormatted = PaiseFormatter::formatInrDecimal((string) $quotation->total_amount);

        $shareMessage = sprintf(
            '%s — Quotation %s for %s (%s). Download PDF: %s',
            $company->name,
            $quotation->quote_number,
            $quotation->party_name,
            $amountFormatted,
            $publicPdfUrl
        );

        $waMeUrl = null;

        $status = 'sent';

        $providerRef = null;

        $errorCode = null;

        if ($channel === 'whatsapp_wa_me') {
            $digits = preg_replace('/[^0-9]/', '', $recipient);

            if (
                is_string($digits)
                && strlen($digits) === 10
            ) {
                $digits = '91'.$digits;
            }

            $waMeUrl = (is_string($digits) && strlen($digits) >= 10)
                ? 'https://wa.me/'.$digits.'?text='.rawurlencode($shareMessage)
                : 'https://wa.me/?text='.rawurlencode($shareMessage);

            $status = 'clicked';
        } elseif ($channel === 'email') {
            if (
                $recipient === ''
                || filter_var($recipient, FILTER_VALIDATE_EMAIL) === false
            ) {
                $status = 'failed';
                $errorCode = 'missing_email';
            } else {
                try {
                    $pdfBytes = $this->pdfRendererService->renderQuotationPdf($company, $quotation, $locale);

                    Mail::to($recipient)->send(new TallyNotificationMail(
                        "{$company->name} — Quotation {$quotation->quote_number}",
                        $shareMessage,
                        $pdfBytes,
                        "quotation-{$quotation->quote_number}.pdf",
                        'application/pdf'
                    ));
                } catch (Throwable) {
                    $status = 'failed';
                    $errorCode = 'mail_delivery_failed';
                }
            }
        } elseif ($channel === 'whatsapp_cloud') {
            $delivery = $this->notifier->sendReminder([
                'company_id' => (int) $company->id,
                'quotation_id' => (int) $quotation->id,
                'party_name' => (string) $quotation->party_name,
                'recipient' => $recipient,
                'locale' => $locale,
                'message' => $shareMessage,
                'statement_url' => $publicPdfUrl,
                'channel' => 'whatsapp_cloud',
            ]);

            $status = (string) ($delivery['status'] ?? 'sent');

            $providerRef = isset($delivery['provider_ref'])
                ? mb_substr((string) $delivery['provider_ref'], 0, 128)
                : null;

            $errorCode = isset($delivery['error_code']) ? (string) $delivery['error_code'] : null;

            if (
                isset($delivery['wa_me_url'])
                && is_string($delivery['wa_me_url'])
                && $delivery['wa_me_url'] !== ''
            ) {
                $waMeUrl = $delivery['wa_me_url'];
            }
        }

        $isDelivered = in_array($status, ['sent', 'clicked'], true);

        $this->communicationLogRepository->create([
            'tally_company_id' => (int) $company->id,
            'dedupe_key' => null,
            'channel' => $channel,
            'message_type' => 'quotation_share',
            'ledger_guid' => $quotation->party_ledger_guid,
            'reference_type' => 'tally_quotation',
            'reference_id' => (int) $quotation->id,
            'recipient_masked' => $recipient !== '' ? substr($recipient, 0, 2).'****'.substr($recipient, -2) : null,
            'locale' => $locale,
            'status' => $status,
            'provider_ref' => $providerRef,
            'error_code' => $errorCode,
            'sent_by_admin_id' => (int) auth()->guard('admin')->id(),
            'sent_at' => $isDelivered ? now() : null,
        ]);

        if ($isDelivered) {
            $quotation = $this->quotationService->markSent($quotation);
        }

        $message = tally_t('tally_sync::app.vouchers.shared-success');

        if ($request->expectsJson()) {
            return response()->json([
                'quotation' => $quotation,
                'status' => $status,
                'wa_me_url' => $waMeUrl,
                'public_pdf_url' => $publicPdfUrl,
                'message' => $message,
            ]);
        }

        return back()
            ->with('success', $message)
            ->with('tally_wa_me_url', $waMeUrl)
            ->with('tally_public_pdf_url', $publicPdfUrl);
    }

    /**
     * Convert a quotation in one click into a Tally Sales Order or Sales Invoice outbox job.
     */
    public function convert(ConvertQuotationRequest $request, int $id): JsonResponse|RedirectResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        $quotation = $this->findCompanyQuotation($company?->id ?? 0, $id);

        $validated = $request->validated();

        $options = $validated;

        $companySettings = is_array($company->settings_json) ? $company->settings_json : [];

        if (isset($companySettings['default_sales_ledger_guid'])) {
            $options['sales_ledger_guid'] = $companySettings['default_sales_ledger_guid'];
        }

        try {
            $job = $validated['target'] === 'sales_order'
                ? $this->quotationService->convertToSalesOrder($quotation, $options, (int) auth()->guard('admin')->id())
                : $this->quotationService->convertToSalesInvoice($quotation, $options, (int) auth()->guard('admin')->id());
        } catch (OutboxValidationException $exception) {
            if ($request->expectsJson()) {
                return response()->json([
                    'error' => $exception->errorCode,
                    'message' => $exception->getMessage(),
                ], $exception->statusCode);
            }

            return back()->with('error', $exception->getMessage());
        }

        $message = tally_t('tally_sync::app.vouchers.quotation-converted', ['id' => $job->id]);

        if ($request->expectsJson()) {
            return response()->json([
                'job_id' => (int) $job->id,
                'entity_type' => $job->entity_type,
                'status' => $job->status,
                'message' => $message,
            ], 201);
        }

        return back()->with('success', $message);
    }

    /**
     * Cancel an unconverted quotation.
     */
    public function cancel(Request $request, int $id): JsonResponse|RedirectResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        $quotation = $this->findCompanyQuotation($company?->id ?? 0, $id);

        try {
            $updated = $this->quotationService->cancel($quotation);
        } catch (OutboxValidationException $exception) {
            if ($request->expectsJson()) {
                return response()->json([
                    'error' => $exception->errorCode,
                    'message' => $exception->getMessage(),
                ], $exception->statusCode);
            }

            return back()->with('error', $exception->getMessage());
        }

        $message = tally_t('tally_sync::app.vouchers.quotation-cancelled');

        if ($request->expectsJson()) {
            return response()->json([
                'quotation' => $updated,
                'message' => $message,
            ]);
        }

        return back()->with('success', $message);
    }

    /**
     * Find a quotation scoped strictly to the active company or abort 404.
     */
    protected function findCompanyQuotation(int $companyId, int $quotationId): TallyQuotation
    {
        $quotation = $this->quotationRepository->getModel()
            ->newQuery()
            ->where('tally_company_id', $companyId)
            ->where('id', $quotationId)
            ->first();

        if (! $quotation instanceof TallyQuotation) {
            abort(404, 'Tally quotation not found.');
        }

        return $quotation;
    }
}
