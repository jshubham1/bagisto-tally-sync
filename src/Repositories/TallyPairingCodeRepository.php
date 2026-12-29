<?php

namespace OpenTally\BagistoTallySync\Repositories;

use OpenTally\BagistoTallySync\Contracts\TallyPairingCode as TallyPairingCodeContract;
use OpenTally\BagistoTallySync\Models\TallyPairingCode;
use Webkul\Core\Eloquent\Repository;

class TallyPairingCodeRepository extends Repository
{
    /**
     * Specify the Concord contract class name.
     */
    public function model(): string
    {
        return TallyPairingCodeContract::class;
    }

    /**
     * Find an active, unconsumed, non-expired pairing code by its SHA-256 hash.
     */
    public function findActiveByHash(string $codeHash): ?TallyPairingCode
    {
        return $this->model
            ->newQuery()
            ->where('code_hash', $codeHash)
            ->whereNull('consumed_at')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->first();
    }

    /**
     * Revoke every active unconsumed pairing code immediately.
     */
    public function revokeAllActive(): int
    {
        return $this->model
            ->newQuery()
            ->whereNull('consumed_at')
            ->whereNull('revoked_at')
            ->update([
                'revoked_at' => now(),
                'updated_at' => now(),
            ]);
    }
}
