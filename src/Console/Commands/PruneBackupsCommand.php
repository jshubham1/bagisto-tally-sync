<?php

namespace OpenTally\BagistoTallySync\Console\Commands;

use Illuminate\Console\Command;
use OpenTally\BagistoTallySync\Services\BackupService;

class PruneBackupsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'tally-sync:prune-backups {--company= : Specific tally_company_id to prune}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Apply GFS retention (7d/4w/12m + pinned) while always preserving the newest verified backup.';

    /**
     * Execute the console command.
     */
    public function handle(BackupService $backupService): int
    {
        $companyOption = $this->option('company');

        $companyId = is_string($companyOption) && $companyOption !== ''
            ? (int) $companyOption
            : null;

        $summary = $backupService->pruneBackups($companyId);

        $this->info("Pruned {$summary['pruned']} backup(s); retained {$summary['kept']} verified snapshot(s).");

        return self::SUCCESS;
    }
}
