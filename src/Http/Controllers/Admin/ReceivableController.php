<?php

namespace OpenTally\BagistoTallySync\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use OpenTally\BagistoTallySync\DataGrids\ReceivableDataGrid;
use OpenTally\BagistoTallySync\Http\Middleware\CheckCompanyPermission;
use OpenTally\BagistoTallySync\Repositories\TallyAdminPreferenceRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyUserAccessRepository;
use OpenTally\BagistoTallySync\Services\AgeingService;

class ReceivableController extends TallyAdminController
{
    /**
     * Maximum parties rendered inline in the HTML ageing matrix before truncation.
     *
     * @var int
     */
    protected const AGEING_MATRIX_HTML_LIMIT = 100;

    /**
     * Create a new controller instance.
     */
    public function __construct(
        protected TallyCompanyRepository $companyRepository,
        protected TallyCompanyUserAccessRepository $accessRepository,
        protected TallyAdminPreferenceRepository $preferenceRepository,
        protected AgeingService $ageingService,
    ) {}

    /**
     * Display customizable-slab Receivables or Payables Ageing with On Account residuals and DataGrid.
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
            return datagrid(ReceivableDataGrid::class)->process();
        }

        $accessible = $this->accessibleCompanies($this->companyRepository, $this->accessRepository);

        $chrome = $this->buildChromeContext($request, $company, $accessible, 'parties');

        $billType = $request->input('bill_type') === 'payable' ? 'payable' : 'receivable';

        $asOfDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->input('as_of_date', ''))
            ? (string) $request->input('as_of_date')
            : now('Asia/Kolkata')->format('Y-m-d');

        $customSlabs = $this->parseCustomSlabs($request->input('slabs'));

        $access = CheckCompanyPermission::resolveActiveAccess($request);

        $allowedLedgerGroups = CheckCompanyPermission::allowedLedgerGroups($access);

        $ageing = $company
            ? $this->ageingService->computeAgeing(
                (int) $company->id,
                $billType,
                $asOfDate,
                $customSlabs,
                null,
                $allowedLedgerGroups
            )
            : null;

        $allParties = is_array($ageing['parties'] ?? null) ? $ageing['parties'] : [];

        $totalAgeingParties = count($allParties);

        $showAllParties = $request->boolean('all');

        $ageingPartiesTruncated = ! $showAllParties
            && $totalAgeingParties > self::AGEING_MATRIX_HTML_LIMIT;

        $displayedAgeingParties = $ageingPartiesTruncated
            ? array_slice($allParties, 0, self::AGEING_MATRIX_HTML_LIMIT)
            : $allParties;

        return view('tally_sync::admin.receivables.index', array_merge($chrome, [
            'billType' => $billType,
            'asOfDate' => $asOfDate,
            'ageing' => $ageing,
            'ageingParties' => $displayedAgeingParties,
            'totalAgeingParties' => $totalAgeingParties,
            'ageingPartiesTruncated' => $ageingPartiesTruncated,
            'showAllPartiesUrl' => $request->fullUrlWithQuery(['all' => '1']),
            'slabsInput' => (string) $request->input('slabs', '30,60,90,120'),
        ]));
    }

    /**
     * Parse a comma-separated list of slab cutoff days into AgeingService slab definitions.
     *
     * @return array<int, array{key: string, min: int, max: int|null}>|null
     */
    protected function parseCustomSlabs(mixed $raw): ?array
    {
        if (
            ! is_string($raw)
            || trim($raw) === ''
        ) {
            return null;
        }

        $numbers = array_values(array_unique(array_filter(
            array_map('intval', explode(',', $raw)),
            static fn (int $days): bool => $days > 0 && $days <= 3650
        )));

        if ($numbers === []) {
            return null;
        }

        sort($numbers);

        $slabs = [];

        $previousMax = -1;

        foreach ($numbers as $cutoff) {
            $min = $previousMax === -1 ? 0 : $previousMax + 1;

            $slabs[] = [
                'key' => "{$min}_{$cutoff}",
                'min' => $min,
                'max' => $cutoff,
            ];

            $previousMax = $cutoff;
        }

        $slabs[] = [
            'key' => "{$previousMax}_plus",
            'min' => $previousMax + 1,
            'max' => null,
        ];

        return $slabs;
    }
}
