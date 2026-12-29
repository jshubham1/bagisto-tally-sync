<?php

namespace OpenTally\BagistoTallySync\Console\Commands;

use Illuminate\Console\Command;
use OpenTally\BagistoTallySync\Events\TallyAgentOffline;
use OpenTally\BagistoTallySync\Repositories\TallyAgentRepository;
use OpenTally\BagistoTallySync\Services\OutboxWriteService;

class CheckHeartbeatsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'tally-sync:check-heartbeats';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Mark silent Tally connectors offline and transition expired outbox leases to verifying.';

    /**
     * Execute the console command.
     */
    public function handle(
        TallyAgentRepository $agentRepository,
        OutboxWriteService $outboxWriteService,
    ): int {
        $offlineMinutes = (int) config('tally-sync.security.heartbeat_offline_minutes', 10);

        $cutoff = now()->subMinutes(max(1, $offlineMinutes));

        $staleAgents = $agentRepository
            ->getModel()
            ->newQuery()
            ->where('status', 'online')
            ->where(static function ($query) use ($cutoff): void {
                $query->whereNull('last_heartbeat_at')
                    ->orWhere('last_heartbeat_at', '<', $cutoff);
            })
            ->get();

        foreach ($staleAgents as $agent) {
            $agentRepository->update([
                'status' => 'offline',
            ], $agent->id);

            TallyAgentOffline::dispatch(
                (int) $agent->id,
                (string) $agent->name,
                $agent->last_heartbeat_at?->toIso8601String(),
            );
        }

        $recoveredLeases = $outboxWriteService->transitionExpiredLeases();

        $this->info("Marked {$staleAgents->count()} agent(s) offline and transitioned {$recoveredLeases} expired outbox lease(s) to verifying.");

        return self::SUCCESS;
    }
}
