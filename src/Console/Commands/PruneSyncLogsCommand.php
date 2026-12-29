<?php

namespace OpenTally\BagistoTallySync\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneSyncLogsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'tally-sync:prune-logs {--days=30 : Number of days of sync runs to retain}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Prune aged Tally sync run telemetry and expired or revoked pairing codes.';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));

        $syncCutoff = now()->subDays($days);

        $latestRunIds = DB::table('tally_sync_runs')
            ->select(DB::raw('MAX(id) as latest_id'))
            ->groupBy(['tally_company_id', 'run_type'])
            ->pluck('latest_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $runsQuery = DB::table('tally_sync_runs')
            ->where('created_at', '<', $syncCutoff);

        if ($latestRunIds !== []) {
            $runsQuery->whereNotIn('id', $latestRunIds);
        }

        $prunedRuns = $runsQuery->delete();

        $pairingCutoff = now()->subDays(7);

        $prunedCodes = DB::table('tally_pairing_codes')
            ->where(static function ($query) use ($pairingCutoff): void {
                $query->where('expires_at', '<', $pairingCutoff)
                    ->orWhere(static function ($nested) use ($pairingCutoff): void {
                        $nested->whereNotNull('revoked_at')
                            ->where('revoked_at', '<', $pairingCutoff);
                    });
            })
            ->delete();

        $this->info("Pruned {$prunedRuns} sync run(s) and {$prunedCodes} expired pairing code(s).");

        return self::SUCCESS;
    }
}
