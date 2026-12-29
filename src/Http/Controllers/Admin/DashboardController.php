<?php

namespace OpenTally\BagistoTallySync\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use OpenTally\BagistoTallySync\Contracts\TallyCatalogBridgeContract;
use OpenTally\BagistoTallySync\Http\Middleware\CheckCompanyPermission;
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
        $presetPeriod = $this->analyticsService->resolvePeriodPreset($request->input('preset'));

        $period = $presetPeriod ?? $this->analyticsService->resolveIndianFyRange(
            $request->input('fy'),
            $request->input('from'),
            $request->input('to'),
            null,
            $request->input('period_mode')
        );

        $fyOptions = $this->availableFyOptions();

        $activeFy = $this->matchActiveFyOption($period, $fyOptions);

        $periodMode = $activeFy !== null && $request->input('period_mode') !== 'custom' && $presetPeriod === null
            ? 'fy'
            : 'custom';

        $inactiveDays = (int) $request->input('inactive_days', 30);

        if (! in_array($inactiveDays, [30, 60, 90, 120], true)) {
            $inactiveDays = 30;
        }

        $granularity = $request->input('granularity') === 'day' ? 'day' : 'month';

        $todayStr = now('Asia/Kolkata')->format('Y-m-d');

        $access = CheckCompanyPermission::resolveActiveAccess($request);

        $canViewPurchaseCost = CheckCompanyPermission::canViewPurchaseCost($access);

        if (! $company) {
            return [
                'period' => $period,
                'activeFy' => $activeFy,
                'periodMode' => $periodMode,
                'periodPresets' => $this->availablePeriodPresets(),
                'inactiveDays' => $inactiveDays,
                'granularity' => $granularity,
                'fyOptions' => $fyOptions,
                'canViewPurchaseCost' => $canViewPurchaseCost,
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

        $todayKpis = $this->analyticsService->dashboardKpis($companyId, $todayStr, $todayStr);

        $kpis = $this->analyticsService->dashboardKpis($companyId, $period['from'], $period['to']);

        $series = $this->analyticsService->comparativeSeries($companyId, $period['from'], $period['to'], $granularity);

        $topSuppliers = $this->analyticsService->topSuppliers($companyId, $period['from'], $period['to'], 8);

        $inactiveItems = $this->analyticsService->inactiveItems($companyId, $inactiveDays, $period['to'], 10);

        $insights = $this->analyticsService->varianceInsights($companyId, $period['from'], $period['to']);

        if (! $canViewPurchaseCost) {
            $todayKpis = $this->redactPurchaseKpis($todayKpis);
            $kpis = $this->redactPurchaseKpis($kpis);
            $series = array_map(static function (array $row): array {
                $row['purchase_paise'] = null;

                return $row;
            }, $series);
            $topSuppliers = array_map(static function (array $row): array {
                $row['total_amount_paise'] = null;
                $row['total_amount_decimal'] = null;

                return $row;
            }, $topSuppliers);
            $inactiveItems = array_map(static function (array $row): array {
                $row['closing_value_paise'] = null;

                return $row;
            }, $inactiveItems);
            $insights = array_values(array_filter(
                $insights,
                static fn (array $row): bool => ($row['metric'] ?? '') !== 'purchase'
            ));
        }

        return [
            'period' => $period,
            'activeFy' => $activeFy,
            'periodMode' => $periodMode,
            'periodPresets' => $this->availablePeriodPresets(),
            'inactiveDays' => $inactiveDays,
            'granularity' => $granularity,
            'fyOptions' => $fyOptions,
            'canViewPurchaseCost' => $canViewPurchaseCost,
            'todayKpis' => $todayKpis,
            'kpis' => $kpis,
            'series' => $series,
            'topCustomers' => $this->analyticsService->topCustomers($companyId, $period['from'], $period['to'], 8),
            'topSuppliers' => $topSuppliers,
            'topItems' => $this->analyticsService->topItems($companyId, $period['from'], $period['to'], 8),
            'inactiveCustomers' => $this->analyticsService->inactiveCustomers($companyId, $inactiveDays, $period['to'], 10),
            'inactiveItems' => $inactiveItems,
            'insights' => $insights,
            'demandAlerts' => $demandAlerts,
        ];
    }

    /**
     * Build selectable Indian Financial Year options with exact Apr 1 to Mar 31 bounds.
     *
     * @return array<int, array{value: string, label: string, from: string, to: string}>
     */
    protected function availableFyOptions(): array
    {
        $now = now('Asia/Kolkata');

        $currentStartYear = $now->month >= 4 ? $now->year : $now->year - 1;

        $options = [];

        for ($offset = 0; $offset <= 3; $offset++) {
            $start = $currentStartYear - $offset;

            $end = $start + 1;

            $shortEnd = substr((string) $end, -2);

            $options[] = [
                'value' => "{$start}-{$shortEnd}",
                'label' => "FY {$start}-{$shortEnd}",
                'from' => sprintf('%04d-04-01', $start),
                'to' => sprintf('%04d-03-31', $end),
            ];
        }

        return $options;
    }

    /**
     * Build quick period preset metadata with resolved date bounds for one-click filters.
     *
     * @return array<int, array{key: string, label: string, from: string, to: string}>
     */
    protected function availablePeriodPresets(): array
    {
        $definitions = [
            'today' => 'Today',
            'yesterday' => 'Yesterday',
            'this_week' => 'This Week',
            'this_month' => 'This Month',
            'this_quarter' => 'This Quarter',
            'current_fy' => 'Current FY',
            'last_fy' => 'Last FY',
        ];

        $presets = [];

        foreach ($definitions as $key => $label) {
            $resolved = $this->analyticsService->resolvePeriodPreset($key);

            if ($resolved !== null) {
                $presets[] = [
                    'key' => $key,
                    'label' => $label,
                    'from' => $resolved['from'],
                    'to' => $resolved['to'],
                ];
            }
        }

        return $presets;
    }

    /**
     * Match a resolved period against the FY option list to highlight the selected FY cleanly.
     *
     * @param  array{from: string, to: string, fy_label: string}  $period
     * @param  array<int, array{value: string, label: string, from: string, to: string}>  $fyOptions
     */
    protected function matchActiveFyOption(array $period, array $fyOptions): ?string
    {
        foreach ($fyOptions as $option) {
            if (
                $period['from'] === $option['from']
                && $period['to'] === $option['to']
            ) {
                return $option['value'];
            }
        }

        return null;
    }

    /**
     * Redact purchase and purchase-order totals when can_view_purchase_cost is disabled.
     *
     * @param  array<string, mixed>  $kpis
     * @return array<string, mixed>
     */
    protected function redactPurchaseKpis(array $kpis): array
    {
        foreach (['purchase', 'purchase_orders', 'receipt_notes', 'debit_notes'] as $key) {
            if (isset($kpis[$key]) && is_array($kpis[$key])) {
                $kpis[$key]['amount_paise'] = null;
                $kpis[$key]['amount_decimal'] = null;
                $kpis[$key]['formatted'] = 'Restricted';
            }
        }

        return $kpis;
    }
}
