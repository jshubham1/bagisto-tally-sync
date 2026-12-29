<?php

namespace OpenTally\BagistoTallySync\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use OpenTally\BagistoTallySync\Repositories\TallyAdminPreferenceRepository;
use OpenTally\BagistoTallySync\Support\TallyLocale;
use Symfony\Component\HttpFoundation\Response;

class SetTallyAdminLocale
{
    /**
     * Create a new middleware instance.
     */
    public function __construct(
        protected TallyAdminPreferenceRepository $preferenceRepository,
    ) {}

    /**
     * Apply the admin user's Tally Sync UI locale while keeping Hinglish safe for vee-validate and EAV.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $locale = $this->resolveLocale($request);

        if ($locale === 'hi_IN') {
            app()->setLocale('hi_IN');

            TallyLocale::set('hi_IN');
        } elseif ($locale === 'hi_Latn') {
            app()->setLocale('en');

            TallyLocale::set('hi_Latn');
        } else {
            app()->setLocale('en');

            TallyLocale::set('en');
        }

        return $next($request);
    }

    /**
     * Resolve the effective UI locale from session cache or admin preferences.
     */
    protected function resolveLocale(Request $request): string
    {
        $sessionLocale = $request->hasSession()
            ? $request->session()->get('tally_ui_locale')
            : null;

        if (
            is_string($sessionLocale)
            && TallyLocale::isSupported($sessionLocale)
        ) {
            return $sessionLocale;
        }

        $admin = auth()->guard('admin')->user();

        if (! $admin) {
            return TallyLocale::DEFAULT_LOCALE;
        }

        $preference = $this->preferenceRepository->findForAdmin((int) $admin->id);

        $resolved = $preference
            && TallyLocale::isSupported((string) $preference->ui_locale)
            ? (string) $preference->ui_locale
            : TallyLocale::DEFAULT_LOCALE;

        if ($request->hasSession()) {
            $request->session()->put('tally_ui_locale', $resolved);
        }

        return $resolved;
    }
}
