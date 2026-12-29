<?php

namespace OpenTally\BagistoTallySync\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use OpenTally\BagistoTallySync\Services\ReminderService;

class SendScheduledRemindersJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Create a new job instance.
     *
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public readonly int $communicationLogId,
        public readonly array $payload,
    ) {
        $this->onQueue((string) config('tally-sync.queue', 'default'));
    }

    /**
     * Deliver a single deduplicated scheduled payment reminder.
     */
    public function handle(ReminderService $reminderService): void
    {
        $reminderService->deliverLoggedReminder($this->communicationLogId, $this->payload);
    }
}
