<?php

namespace OpenTally\BagistoTallySync\Console\Commands;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyRepository;

class ScheduleBackupsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'tally-sync:schedule-backups
                            {--company= : Specific tally_company_id to evaluate}
                            {--now= : Override IST evaluation time (YYYY-MM-DD HH:MM)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Queue automated cloud backups for Tally companies whose backup policy schedule is due.';

    /**
     * Execute the console command.
     */
    public function handle(TallyCompanyRepository $companyRepository): int
    {
        $nowOption = $this->option('now');

        $nowIst = is_string($nowOption) && trim($nowOption) !== ''
            ? Carbon::parse(trim($nowOption), 'Asia/Kolkata')->setTimezone('Asia/Kolkata')
            : Carbon::now('Asia/Kolkata');

        $query = $companyRepository
            ->getModel()
            ->newQuery()
            ->where('sync_enabled', true);

        $companyOption = $this->option('company');

        if (
            is_string($companyOption)
            && trim($companyOption) !== ''
        ) {
            $query->where('id', (int) $companyOption);
        }

        $companies = $query->orderBy('id')->get();

        $triggered = 0;

        foreach ($companies as $company) {
            if (! $this->isBackupDue($company, $nowIst)) {
                continue;
            }

            $companyRepository->update([
                'backup_requested_at' => now(),
            ], (int) $company->id);

            $triggered++;
        }

        $this->info("Scheduled automated backup requests for {$triggered} of {$companies->count()} company(ies).");

        return self::SUCCESS;
    }

    /**
     * Evaluate whether a company's backup_policy_json requires a fresh backup at the given IST time.
     */
    protected function isBackupDue(TallyCompany $company, Carbon $nowIst): bool
    {
        if ($company->backup_requested_at !== null) {
            return false;
        }

        $policy = array_merge(
            (array) config('tally-sync.default_backup_policy', []),
            is_array($company->backup_policy_json) ? $company->backup_policy_json : []
        );

        if (! (bool) ($policy['enabled'] ?? true)) {
            return false;
        }

        $cadence = strtolower(trim((string) ($policy['cadence'] ?? $policy['schedule'] ?? 'daily')));

        if (! in_array($cadence, ['daily', 'weekly', 'monthly'], true)) {
            return false;
        }

        $timeIst = trim((string) ($policy['time_ist'] ?? '02:00'));

        if (preg_match('/^\d{2}:\d{2}$/', $timeIst) !== 1) {
            $timeIst = '02:00';
        }

        if ($nowIst->format('H:i') < $timeIst) {
            return false;
        }

        $latestRow = DB::table('tally_backup_snapshots')
            ->where('tally_company_id', $company->id)
            ->whereIn('status', ['uploading', 'verifying', 'verified'])
            ->selectRaw('COALESCE(verified_at, created_at) as snapshot_at')
            ->orderByDesc(DB::raw('COALESCE(verified_at, created_at)'))
            ->first();

        $latestRaw = $latestRow !== null ? ($latestRow->snapshot_at ?? null) : null;

        $latestIst = is_string($latestRaw) && $latestRaw !== ''
            ? Carbon::parse($latestRaw)->setTimezone('Asia/Kolkata')
            : null;

        if ($cadence === 'daily') {
            return $latestIst === null
                || $latestIst->format('Y-m-d') < $nowIst->format('Y-m-d');
        }

        if ($cadence === 'weekly') {
            $hasExplicitDay = array_key_exists('day_of_week', $policy)
                && $policy['day_of_week'] !== null
                && $policy['day_of_week'] !== '';

            if ($hasExplicitDay) {
                $targetDay = max(0, min(6, (int) $policy['day_of_week']));

                if ($nowIst->dayOfWeek !== $targetDay) {
                    return false;
                }

                return $latestIst === null
                    || $latestIst->format('Y-m-d') < $nowIst->format('Y-m-d');
            }

            if ($latestIst === null) {
                return true;
            }

            return (int) $latestIst->copy()->startOfDay()->diffInDays($nowIst->copy()->startOfDay()) >= 7;
        }

        $hasExplicitDom = array_key_exists('day_of_month', $policy)
            && $policy['day_of_month'] !== null
            && $policy['day_of_month'] !== '';

        if ($hasExplicitDom) {
            $targetDom = max(1, min(28, (int) $policy['day_of_month']));

            if ($nowIst->day !== $targetDom) {
                return false;
            }
        }

        return $latestIst === null
            || $latestIst->format('Y-m') < $nowIst->format('Y-m');
    }
}
