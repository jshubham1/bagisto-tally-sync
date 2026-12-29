<?php

namespace OpenTally\BagistoTallySync\Console\Commands;

use Illuminate\Console\Command;
use OpenTally\BagistoTallySync\Jobs\GenerateOwnerDigestJob;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyRepository;
use OpenTally\BagistoTallySync\Services\DigestService;

class GenerateMonthlyReportCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'tally-sync:generate-monthly-report
                            {--company= : Specific tally_company_id to target}
                            {--month= : Target month in YYYY-MM format}
                            {--locale=en : Report PDF locale (en, hi_Latn, hi_IN)}
                            {--sync : Compile reports synchronously instead of queueing}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Compile and archive Monthly Business Report PDFs for synced Tally companies.';

    /**
     * Execute the console command.
     */
    public function handle(
        TallyCompanyRepository $companyRepository,
        DigestService $digestService,
    ): int {
        $query = $companyRepository
            ->getModel()
            ->newQuery()
            ->where('sync_enabled', true);

        $companyOption = $this->option('company');

        if (
            is_string($companyOption)
            && $companyOption !== ''
        ) {
            $query->where('id', (int) $companyOption);
        }

        $companies = $query->orderBy('id')->get();

        $monthOption = is_string($this->option('month')) && $this->option('month') !== ''
            ? $this->option('month')
            : null;

        $locale = (string) ($this->option('locale') ?: 'en');

        $runSync = (bool) $this->option('sync');

        $year = null;

        $month = null;

        if (
            $monthOption !== null
            && preg_match('/^(\d{4})-(\d{2})$/', $monthOption, $matches)
        ) {
            $year = (int) $matches[1];
            $month = (int) $matches[2];
        }

        foreach ($companies as $company) {
            if ($runSync) {
                $digestService->generateMonthlyBusinessReport($company, $year, $month, $locale);
            } else {
                GenerateOwnerDigestJob::dispatch((int) $company->id, 'monthly', $monthOption, $locale);
            }
        }

        $this->info("Processed monthly business report for {$companies->count()} company(ies).");

        return self::SUCCESS;
    }
}
