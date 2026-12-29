<?php

namespace OpenTally\BagistoTallySync\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyRepository;
use OpenTally\BagistoTallySync\Services\DigestService;

class GenerateOwnerDigestJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Create a new job instance.
     */
    public function __construct(
        public readonly int $companyId,
        public readonly string $digestType = 'daily',
        public readonly ?string $dateOrMonth = null,
        public readonly string $locale = 'hi_Latn',
    ) {
        $this->onQueue((string) config('tally-sync.queue', 'default'));
    }

    /**
     * Generate and deliver the requested daily digest or monthly business report.
     */
    public function handle(
        DigestService $digestService,
        TallyCompanyRepository $companyRepository,
    ): void {
        $company = $companyRepository->find($this->companyId);

        if (! $company instanceof TallyCompany) {
            return;
        }

        if ($this->digestType === 'monthly') {
            $year = null;

            $month = null;

            if (
                $this->dateOrMonth !== null
                && preg_match('/^(\d{4})-(\d{2})$/', $this->dateOrMonth, $matches)
            ) {
                $year = (int) $matches[1];
                $month = (int) $matches[2];
            }

            $digestService->generateMonthlyBusinessReport($company, $year, $month, $this->locale);

            return;
        }

        $digestService->sendDailyDigest($company, $this->dateOrMonth, $this->locale);
    }
}
