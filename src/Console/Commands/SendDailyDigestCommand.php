<?php

namespace OpenTally\BagistoTallySync\Console\Commands;

use Illuminate\Console\Command;
use OpenTally\BagistoTallySync\Jobs\GenerateOwnerDigestJob;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyRepository;
use OpenTally\BagistoTallySync\Services\DigestService;

class SendDailyDigestCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'tally-sync:send-daily-digest
                            {--company= : Specific tally_company_id to target}
                            {--date= : Override digest date (YYYY-MM-DD)}
                            {--locale=hi_Latn : Digest locale (en, hi_Latn, hi_IN)}
                            {--sync : Run digest generation synchronously instead of queueing}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Dispatch daily evening owner business summary digests for synced Tally companies.';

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

        $date = is_string($this->option('date')) && $this->option('date') !== ''
            ? $this->option('date')
            : null;

        $locale = (string) ($this->option('locale') ?: 'hi_Latn');

        $runSync = (bool) $this->option('sync');

        foreach ($companies as $company) {
            if ($runSync) {
                $digestService->sendDailyDigest($company, $date, $locale);
            } else {
                GenerateOwnerDigestJob::dispatch((int) $company->id, 'daily', $date, $locale);
            }
        }

        $this->info("Processed daily digest for {$companies->count()} company(ies).");

        return self::SUCCESS;
    }
}
