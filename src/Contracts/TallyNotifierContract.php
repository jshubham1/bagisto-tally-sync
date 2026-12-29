<?php

namespace OpenTally\BagistoTallySync\Contracts;

interface TallyNotifierContract
{
    /**
     * Deliver a payment reminder notification through the configured transport.
     */
    public function sendReminder(array $payload): array;

    /**
     * Deliver a scheduled owner digest notification.
     */
    public function sendDigest(array $payload): array;

    /**
     * Deliver an operational alert notification.
     */
    public function sendAlert(array $payload): array;
}
