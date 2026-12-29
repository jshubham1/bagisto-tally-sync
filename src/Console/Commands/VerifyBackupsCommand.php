<?php

namespace OpenTally\BagistoTallySync\Console\Commands;

use Illuminate\Console\Command;
use OpenTally\BagistoTallySync\Services\BackupService;

class VerifyBackupsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'tally-sync:verify-backups {--company= : Specific tally_company_id to verify}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Verify storage object existence, size, and checksum integrity for verified Tally backups.';

    /**
     * Execute the console command.
     */
    public function handle(BackupService $backupService): int
    {
        $companyOption = $this->option('company');

        $companyId = is_string($companyOption) && $companyOption !== ''
            ? (int) $companyOption
            : null;

        $summary = $backupService->verifyBackups($companyId);

        $failedCount = count($summary['failed']);

        $this->info("Verified {$summary['passed']}/{$summary['checked']} backup(s); {$failedCount} failure(s).");

        return $failedCount > 0 ? self::FAILURE : self::SUCCESS;
    }
}
