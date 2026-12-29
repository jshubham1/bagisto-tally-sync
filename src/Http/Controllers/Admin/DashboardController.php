<?php

namespace OpenTally\BagistoTallySync\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use OpenTally\BagistoTallySync\Contracts\TallyCatalogBridgeContract;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Repositories\TallyAdminPreferenceRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyUserAccessRepository;
use OpenTally\BagistoTallySync\Services\AnalyticsService;
use OpenTally\BagistoTallySync\Support\TallyLocale;

class DashboardController extends TallyAdminController
{
    /**
     * Create a new controller instance.
     */
    public function __construct(
        protected TallyCompanyRepository $companyRepository,
        protected TallyCompanyUserAccessRepository $accessRepository,
        protected TallyAdminPreferenceRepository $preferenceRepository,
        protected AnalyticsService $analyticsService,
        protected TallyCatalogBridgeContract $catalogBridge,
    ) {}

    /**
     * Render the Tally Pulse 360-degree dashboard or return localized JSON payload.
     */
    public function index(Request $request): View|JsonResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        $accessible = $this->accessibleCompanies($this->companyRepository, $this->accessRepository);

        $chrome = $this->buildChromeContext($request, $company, $accessible, 'dashboard');

        $payload = $this->buildDashboardPayload($request, $company);

        if ($request->expectsJson()) {
            return response()->json(array_merge([
                'route' => $request->route()?->getName(),
                'app_locale' => app()->getLocale(),
                'tally_locale' => TallyLocale::code(),
                'title' => tally_t('tally_sync::app.dashboard.title'),
            ], $payload));
        }

        return view('tally_sync::admin.dashboard.index', array_merge($chrome, $payload));
    }

    /**
     * Return JSON KPIs, comparative time series, and insights for live period switching.
     */
    public function stats(Request $request): JsonResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        return response()->json($this->buildDashboardPayload($request, $company));
    }

    /**
     * Compile all 360-degree dashboard KPIs, charts, rankings, inactive entities, and demand alerts.
     *
     * @return array<string, mixed>
     */
    protected function buildDashboardPayload(Request $request, ?TallyCompany $company): array
    {
        $period = $this->analyticsService->resolveIndianFyRange(
            $request->input('fy'),
            $request->input('from'),
            $request->input('to')
        );

        $inactiveDays = (int) $request->input('inactive_days', 30);

        if (! in_array($inactiveDays, [30, 60, 90, 120], true)) {
            $inactiveDays = 30;
        }

        $granularity = $request->input('granularity') === 'day' ? 'day' : 'month';

        $todayStr = now('Asia/Kolkata')->format('Y-m-d');

        if (! $company) {
            return [
                'period' => $period,
                'inactiveDays' => $inactiveDays,
                'granularity' => $granularity,
                'fyOptions' => $this->availableFyOptions(),
                'todayKpis' => null,
                'kpis' => null,
                'series' => [],
                'topCustomers' => [],
                'topSuppliers' => [],
                'topItems' => [],
                'inactiveCustomers' => [],
                'inactiveItems' => [],
                'insights' => [],
                'demandAlerts' => [],
            ];
        }

        $companyId = (int) $company->id;

        $demandAlerts = method_exists($this->catalogBridge, 'getDemandStockAlerts')
            ? (array) $this->catalogBridge->getDemandStockAlerts($companyId)
            : [];

        return [
            'period' => $period,
            'inactiveDays' => $inactiveDays,
            'granularity' => $granularity,
            'fyOptions' => $this->availableFyOptions(),
            'todayKpis' => $this->analyticsService->dashboardKpis($companyId, $todayStr, $todayStr),
            'kpis' => $this->analyticsService->dashboardKpis($companyId, $period['from'], $period['to']),
            'series' => $this->analyticsService->comparativeSeries($companyId, $period['from'], $period['to'], $granularity),
            'topCustomers' => $this->analyticsService->topCustomers($companyId, $period['from'], $period['to'], 8),
            'topSuppliers' => $this->analyticsService->topSuppliers($companyId, $period['from'], $period['to'], 8),
            'topItems' => $this->analyticsService->topItems($companyId, $period['from'], $period['to'], 8),
            'inactiveCustomers' => $this->analyticsService->inactiveCustomers($companyId, $inactiveDays, $period['to'], 10),
            'inactiveItems' => $this->analyticsService->inactiveItems($companyId, $inactiveDays, $period['to'], 10),
            'insights' => $this->analyticsService->varianceInsights($companyId, $period['from'], $period['to']),
            'demandAlerts' => $demandAlerts,
        ];
    }

    /**
     * Build selectable Indian Financial Year dropdown options covering current and prior 3 years.
     *
     * @return array<int, array{value: string, label: string}>
     */
    protected function availableFyOptions(): array
    {
        $now = now('Asia/Kolkata');

        $currentStartYear = $now->month >= 4 ? $now->year : $now->year - 1;

        $options = [];

        for ($offset = 0; $offset <= 3; $offset++) {
            $start = $currentStartYear - $offset;

            $shortEnd = substr((string) ($start + 1), -2);

            $options[] = [
                'value' => "{$start}-{$shortEnd}",
                'label' => "FY {$start}-{$shortEnd}",
            ];
        }

        return $options;
    }
}
