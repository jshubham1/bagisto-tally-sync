<?php

namespace OpenTally\BagistoTallySync\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use OpenTally\BagistoTallySync\Http\Requests\UpdateCompanyPreferenceRequest;
use OpenTally\BagistoTallySync\Http\Requests\UpdateLocalePreferenceRequest;
use OpenTally\BagistoTallySync\Repositories\TallyAdminPreferenceRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyUserAccessRepository;
use OpenTally\BagistoTallySync\Support\TallyLocale;

class PreferenceController extends TallyAdminController
{
    /**
     * Create a new controller instance.
     */
    public function __construct(
        protected TallyAdminPreferenceRepository $preferenceRepository,
        protected TallyCompanyRepository $companyRepository,
        protected TallyCompanyUserAccessRepository $accessRepository,
    ) {}

    /**
     * Persist and activate the signed-in admin user's Tally Sync display locale.
     */
    public function updateLocale(UpdateLocalePreferenceRequest $request): JsonResponse|RedirectResponse
    {
        $admin = auth()->guard('admin')->user();

        $validated = $request->validated();

        $uiLocale = (string) $validated['ui_locale'];

        $attributes = [
            'ui_locale' => $uiLocale,
        ];

        if (isset($validated['whatsapp_template_locale'])) {
            $attributes['whatsapp_template_locale'] = (string) $validated['whatsapp_template_locale'];
        }

        $preference = $this->preferenceRepository->upsertForAdmin((int) $admin->id, $attributes);

        if ($request->hasSession()) {
            $request->session()->put('tally_ui_locale', $uiLocale);
        }

        TallyLocale::set($uiLocale);

        if ($uiLocale === 'hi_IN') {
            app()->setLocale('hi_IN');
        } else {
            app()->setLocale('en');
        }

        if ($request->expectsJson()) {
            return response()->json([
                'ui_locale' => $preference->ui_locale,
                'app_locale' => app()->getLocale(),
                'tally_locale' => TallyLocale::code(),
                'message' => tally_t('tally_sync::app.locales.switched'),
            ]);
        }

        return back()->with('success', tally_t('tally_sync::app.locales.switched'));
    }

    /**
     * Persist and activate the signed-in admin user's active Tally company after RBAC check.
     */
    public function updateCompany(UpdateCompanyPreferenceRequest $request): JsonResponse|RedirectResponse
    {
        $admin = auth()->guard('admin')->user();

        $companyId = (int) $request->validated('company_id');

        $company = $this->companyRepository->getModel()->newQuery()->find($companyId);

        if (! $company) {
            abort(404, 'Tally company not found.');
        }

        if (! $this->isSuperAdmin()) {
            $access = $this->accessRepository->findForCompanyAndAdmin($companyId, (int) $admin->id);

            if (! $access) {
                abort(403, 'You do not have access to this Tally company.');
            }
        }

        $this->preferenceRepository->upsertForAdmin((int) $admin->id, [
            'default_company_id' => $companyId,
        ]);

        if ($request->hasSession()) {
            $request->session()->put('tally_active_company_id', $companyId);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'company_id' => $companyId,
                'company_name' => $company->name,
                'message' => tally_t('tally_sync::app.locales.company-switched'),
            ]);
        }

        return back()->with('success', tally_t('tally_sync::app.locales.company-switched'));
    }
}
