<?php

namespace OpenTally\BagistoTallySync\Console\Commands;

use Illuminate\Console\Command;
use OpenTally\BagistoTallySync\Services\ReminderService;

class DispatchRemindersCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'tally-sync:dispatch-reminders';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Evaluate enabled payment reminder rules and queue deduplicated due reminders.';

    /**
     * Execute the console command.
     */
    public function handle(ReminderService $reminderService): int
    {
        $summary = $reminderService->evaluateAndDispatchDueRules();

        $this->info(sprintf(
            'Evaluated %d rule(s): queued %d reminder(s), skipped %d paid, skipped %d duplicate.',
            $summary['rules_evaluated'],
            $summary['reminders_queued'],
            $summary['skipped_paid'],
            $summary['skipped_duplicate'],
        ));

        return self::SUCCESS;
    }
}
