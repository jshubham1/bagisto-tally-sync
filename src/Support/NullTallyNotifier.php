<?php

namespace OpenTally\BagistoTallySync\Support;

use OpenTally\BagistoTallySync\Contracts\TallyNotifierContract;

class NullTallyNotifier implements TallyNotifierContract
{
    /**
     * Return a no-op result for reminder notifications when no external transport is bound.
     */
    public function sendReminder(array $payload): array
    {
        return [
            'sent' => false,
            'channel' => 'null',
            'provider_ref' => null,
        ];
    }

    /**
     * Return a no-op result for digest notifications when no external transport is bound.
     */
    public function sendDigest(array $payload): array
    {
        return [
            'sent' => false,
            'channel' => 'null',
            'provider_ref' => null,
        ];
    }

    /**
     * Return a no-op result for operational alerts when no external transport is bound.
     */
    public function sendAlert(array $payload): array
    {
        return [
            'sent' => false,
            'channel' => 'null',
            'provider_ref' => null,
        ];
    }
}
