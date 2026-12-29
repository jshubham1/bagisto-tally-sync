<?php

namespace OpenTally\BagistoTallySync\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Mail;
use Illuminate\View\View;
use OpenTally\BagistoTallySync\Contracts\TallyNotifierContract;
use OpenTally\BagistoTallySync\DataGrids\VoucherDataGrid;
use OpenTally\BagistoTallySync\Exceptions\OutboxValidationException;
use OpenTally\BagistoTallySync\Http\Middleware\CheckCompanyPermission;
use OpenTally\BagistoTallySync\Http\Requests\CancelVoucherRequest;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Models\TallyVoucher;
use OpenTally\BagistoTallySync\Repositories\TallyAdminPreferenceRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCommunicationLogRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyUserAccessRepository;
use OpenTally\BagistoTallySync\Repositories\TallyLedgerRepository;
use OpenTally\BagistoTallySync\Repositories\TallyVoucherRepository;
use OpenTally\BagistoTallySync\Services\OutboxWriteService;
use OpenTally\BagistoTallySync\Services\PdfRendererService;
use OpenTally\BagistoTallySync\Services\TallyNotificationMail;
use OpenTally\BagistoTallySync\Support\EwayJsonExporter;
use OpenTally\BagistoTallySync\Support\PaiseFormatter;
use OpenTally\BagistoTallySync\Support\TallyLocale;
use Throwable;

class VoucherController extends TallyAdminController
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
     * Voucher parent types considered purchase-cost sensitive under RBAC.
     *
     * @var array<int, string>
     */
    protected const PURCHASE_VOUCHER_TYPES = [
        'purchase',
        'purchase_order',
        'receipt_note',
        'debit_note',
    ];

    /**
     * Create a new controller instance.
     */
    public function __construct(
        protected TallyCompanyRepository $companyRepository,
        protected TallyCompanyUserAccessRepository $accessRepository,
        protected TallyAdminPreferenceRepository $preferenceRepository,
        protected TallyVoucherRepository $voucherRepository,
        protected TallyLedgerRepository $ledgerRepository,
        protected TallyCommunicationLogRepository $communicationLogRepository,
        protected PdfRendererService $pdfRendererService,
        protected EwayJsonExporter $ewayJsonExporter,
        protected OutboxWriteService $outboxWriteService,
        protected TallyNotifierContract $notifier,
    ) {}

    /**
     * Display the unified voucher register or serve VoucherDataGrid AJAX rows.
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
            return datagrid(VoucherDataGrid::class)->process();
        }

        $accessible = $this->accessibleCompanies($this->companyRepository, $this->accessRepository);

        $chrome = $this->buildChromeContext($request, $company, $accessible, 'vouchers');

        $access = CheckCompanyPermission::resolveActiveAccess($request);

        $allowedReadTypes = CheckCompanyPermission::allowedVoucherTypesForAction($access, 'read');

        return view('tally_sync::admin.vouchers.index', array_merge($chrome, [
            'statusFilter' => (string) $request->input('status_filter', ''),
            'voucherTypeFilter' => (string) $request->input('voucher_type_parent', ''),
            'voucherTypes' => $allowedReadTypes ?? OutboxWriteService::VOUCHER_ENTITY_TYPES,
        ]));
    }

    /**
     * Display voucher lines, GST ledger entries, narration, and actions (HTML or drawer JSON).
     */
    public function show(Request $request, int $id): View|JsonResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        $voucher = $this->findAuthorizedVoucher($request, $company?->id ?? 0, $id, 'read');

        $voucher->load(['lines', 'ledgerEntries']);

        $access = CheckCompanyPermission::resolveActiveAccess($request);

        $redactPurchaseCost = ! CheckCompanyPermission::canViewPurchaseCost($access)
            && in_array((string) $voucher->voucher_type_parent, self::PURCHASE_VOUCHER_TYPES, true);

        if ($redactPurchaseCost) {
            $voucher->setAttribute('total_amount', null);
            $voucher->setAttribute('taxable_amount', null);
            $voucher->setAttribute('tax_amount', null);

            foreach ($voucher->lines as $line) {
                $line->setAttribute('rate', null);
                $line->setAttribute('amount', null);
            }

            foreach ($voucher->ledgerEntries as $entry) {
                $entry->setAttribute('signed_amount', null);
            }
        }

        $publicPdfUrl = $this->pdfRendererService->signedPublicPdfUrl(
            'voucher',
            (int) $voucher->id,
            (int) $company->id,
            ['locale' => TallyLocale::code()]
        );

        if ($request->expectsJson()) {
            return response()->json([
                'voucher' => $voucher,
                'formatted_total' => $redactPurchaseCost
                    ? 'Restricted'
                    : PaiseFormatter::formatInrDecimal((string) $voucher->total_amount),
                'purchase_cost_redacted' => $redactPurchaseCost,
                'pdf_url' => route('admin.tally_sync.vouchers.pdf', $voucher->id),
                'public_pdf_url' => $publicPdfUrl,
                'thermal_url' => route('admin.tally_sync.vouchers.thermal', $voucher->id),
                'eway_url' => route('admin.tally_sync.vouchers.eway_json', $voucher->id),
            ]);
        }

        $accessible = $this->accessibleCompanies($this->companyRepository, $this->accessRepository);

        $chrome = $this->buildChromeContext($request, $company, $accessible, 'vouchers');

        $partyLedger = $voucher->party_ledger_guid
            ? $this->ledgerRepository->getModel()->newQuery()
                ->where('tally_company_id', $company->id)
                ->where('tally_guid', $voucher->party_ledger_guid)
                ->first()
            : null;

        return view('tally_sync::admin.vouchers.view', array_merge($chrome, [
            'voucher' => $voucher,
            'partyLedger' => $partyLedger,
            'publicPdfUrl' => $publicPdfUrl,
            'purchaseCostRedacted' => $redactPurchaseCost,
            'allowExternalCancel' => $this->isSuperAdmin()
                && (bool) (($company->write_policy_json['allow_cancel_external_vouchers'] ?? false)),
        ]));
    }

    /**
     * Stream a branded GST invoice PDF with dynamic NPCI UPI QR in the requested template and locale.
     */
    public function pdf(Request $request, int $id): Response
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        $voucher = $this->findAuthorizedVoucher($request, $company?->id ?? 0, $id, 'read');

        $rawTemplate = strtolower(trim((string) $request->input('template', 'tally_classic')));

        $template = self::TEMPLATE_ALIASES[$rawTemplate] ?? 'classic';

        $locale = TallyLocale::normalize((string) $request->input('locale', TallyLocale::code()));

        $bytes = $this->pdfRendererService->renderInvoicePdf($company, $voucher, $template, $locale);

        $safeNumber = preg_replace('/[^a-zA-Z0-9_-]/', '-', (string) ($voucher->voucher_number ?: $voucher->id));

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="voucher-'.$safeNumber.'.pdf"',
        ]);
    }

    /**
     * Render a print-ready 58mm or 80mm thermal POS slip HTML view.
     */
    public function thermal(Request $request, int $id): Response
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        $voucher = $this->findAuthorizedVoucher($request, $company?->id ?? 0, $id, 'read');

        $width = (int) $request->input('width', 80) === 58 ? 58 : 80;

        $locale = TallyLocale::normalize((string) $request->input('locale', TallyLocale::code()));

        $html = $this->pdfRendererService->renderThermalHtml($company, $voucher, $width, $locale);

        return response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    /**
     * Download free 1-click NIC offline e-Way Bill JSON for a synced voucher.
     */
    public function ewayJson(Request $request, int $id): Response
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        $voucher = $this->findAuthorizedVoucher($request, $company?->id ?? 0, $id, 'read');

        $voucher->load('lines');

        $json = $this->ewayJsonExporter->exportJson(
            $voucher->toArray(),
            $company->toArray(),
            $voucher->lines->toArray()
        );

        $safeNumber = preg_replace('/[^a-zA-Z0-9_-]/', '-', (string) ($voucher->voucher_number ?: $voucher->id));

        return response($json, 200, [
            'Content-Type' => 'application/json',
            'Content-Disposition' => 'attachment; filename="eway-'.$safeNumber.'.json"',
        ]);
    }

    /**
     * Log and dispatch WhatsApp or Email sharing using an expiring signed public PDF link.
     */
    public function share(Request $request, int $id): JsonResponse|RedirectResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        $voucher = $this->findAuthorizedVoucher($request, $company?->id ?? 0, $id, 'read');

        $channel = in_array($request->input('channel'), ['whatsapp_wa_me', 'whatsapp_cloud', 'email'], true)
            ? (string) $request->input('channel')
            : 'whatsapp_wa_me';

        $locale = TallyLocale::normalize((string) $request->input('locale', TallyLocale::code()));

        $recipient = trim((string) $request->input('recipient', ''));

        $publicPdfUrl = $this->pdfRendererService->signedPublicPdfUrl(
            'voucher',
            (int) $voucher->id,
            (int) $company->id,
            ['locale' => $locale]
        );

        $amountFormatted = PaiseFormatter::formatInrDecimal((string) $voucher->total_amount);

        $shareMessage = sprintf(
            '%s — %s %s (%s). Download PDF: %s',
            $company->name,
            $voucher->voucher_type,
            (string) ($voucher->voucher_number ?: '#'.$voucher->id),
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

            $hasValidPhone = is_string($digits)
                && strlen($digits) >= 10;

            $waMeUrl = $hasValidPhone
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
                    Mail::to($recipient)->send(new TallyNotificationMail(
                        "{$company->name} - {$voucher->voucher_type} ".($voucher->voucher_number ?: $voucher->id),
                        $shareMessage
                    ));
                } catch (Throwable) {
                    $status = 'failed';
                    $errorCode = 'mail_delivery_failed';
                }
            }
        } elseif ($channel === 'whatsapp_cloud') {
            $delivery = $this->notifier->sendReminder([
                'company_id' => (int) $company->id,
                'voucher_id' => (int) $voucher->id,
                'party_name' => (string) ($voucher->party_name ?? ''),
                'recipient' => $recipient,
                'locale' => $locale,
                'message' => $shareMessage,
                'statement_url' => $publicPdfUrl,
                'channel' => 'whatsapp_cloud',
            ]);

            $status = (string) ($delivery['status'] ?? 'sent');

            $providerRef = isset($delivery['provider_ref'])
                ? (string) $delivery['provider_ref']
                : null;

            $errorCode = isset($delivery['error_code'])
                ? (string) $delivery['error_code']
                : null;

            if (
                isset($delivery['wa_me_url'])
                && is_string($delivery['wa_me_url'])
                && $delivery['wa_me_url'] !== ''
            ) {
                $waMeUrl = $delivery['wa_me_url'];
            }
        }

        $this->communicationLogRepository->create([
            'tally_company_id' => (int) $company->id,
            'dedupe_key' => null,
            'channel' => $channel,
            'message_type' => 'invoice_share',
            'ledger_guid' => $voucher->party_ledger_guid,
            'reference_type' => 'tally_voucher',
            'reference_id' => (int) $voucher->id,
            'recipient_masked' => $recipient !== '' ? substr($recipient, 0, 2).'****'.substr($recipient, -2) : null,
            'locale' => $locale,
            'status' => $status,
            'provider_ref' => $providerRef,
            'error_code' => $errorCode,
            'sent_by_admin_id' => (int) auth()->guard('admin')->id(),
            'sent_at' => $status === 'failed' ? null : now(),
        ]);

        $this->voucherRepository->update([
            'shared_at' => now(),
            'share_count' => (int) $voucher->share_count + 1,
        ], (int) $voucher->id);

        $message = tally_t('tally_sync::app.vouchers.shared-success');

        if ($request->expectsJson()) {
            return response()->json([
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
     * Queue a safe full-body ACTION="Cancel" reversal for an OpenTally-originated voucher.
     */
    public function cancel(CancelVoucherRequest $request, int $id): JsonResponse|RedirectResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        $voucher = $this->findAuthorizedVoucher($request, $company?->id ?? 0, $id, 'cancel');

        return $this->dispatchCancel($request, $company, $voucher, $this->isSuperAdmin());
    }

    /**
     * Queue a safe ACTION="Cancel" reversal for an externally created Tally voucher (Super Admin only).
     */
    public function cancelExternal(CancelVoucherRequest $request, int $id): JsonResponse|RedirectResponse
    {
        $this->requireSuperAdmin();

        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        $voucher = $this->findAuthorizedVoucher($request, $company?->id ?? 0, $id, 'cancel');

        return $this->dispatchCancel($request, $company, $voucher, true);
    }

    /**
     * Invoke OutboxWriteService::enqueueCancel and format JSON or flash redirect responses.
     */
    protected function dispatchCancel(
        CancelVoucherRequest $request,
        TallyCompany $company,
        TallyVoucher $voucher,
        bool $isSuperAdmin,
    ): JsonResponse|RedirectResponse {
        try {
            $job = $this->outboxWriteService->enqueueCancel(
                $company,
                $voucher,
                (int) auth()->guard('admin')->id(),
                $isSuperAdmin,
                $request->validated('reason')
            );
        } catch (OutboxValidationException $exception) {
            if ($request->expectsJson()) {
                return response()->json([
                    'error' => $exception->errorCode,
                    'message' => $exception->getMessage(),
                ], $exception->statusCode);
            }

            return back()->with('error', $exception->getMessage());
        }

        $message = tally_t('tally_sync::app.vouchers.cancel-queued', ['id' => $job->id]);

        if ($request->expectsJson()) {
            return response()->json([
                'job_id' => (int) $job->id,
                'status' => $job->status,
                'message' => $message,
            ], 201);
        }

        return back()->with('success', $message);
    }

    /**
     * Resolve a company-scoped voucher and enforce voucher:<type>:<action> RBAC permissions.
     */
    protected function findAuthorizedVoucher(Request $request, int $companyId, int $voucherId, string $action): TallyVoucher
    {
        $voucher = $this->voucherRepository->getModel()
            ->newQuery()
            ->where('tally_company_id', $companyId)
            ->where('id', $voucherId)
            ->first();

        if (! $voucher instanceof TallyVoucher) {
            abort(404, 'Tally voucher not found.');
        }

        $access = CheckCompanyPermission::resolveActiveAccess($request);

        if (! CheckCompanyPermission::allowsVoucherAction($access, (string) $voucher->voucher_type_parent, $action)) {
            abort(403, 'You do not have permission for this voucher type.');
        }

        return $voucher;
    }
}
