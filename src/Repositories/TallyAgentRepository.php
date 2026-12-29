<?php

namespace OpenTally\BagistoTallySync\Repositories;

use OpenTally\BagistoTallySync\Contracts\TallyAgent as TallyAgentContract;
use OpenTally\BagistoTallySync\Models\TallyAgent;
use Webkul\Core\Eloquent\Repository;

class TallyAgentRepository extends Repository
{
    /**
     * Specify the Concord contract class name.
     */
    public function model(): string
    {
        return TallyAgentContract::class;
    }

    /**
     * Find an agent matching the active SHA-256 token hash.
     */
    public function findByTokenHash(string $tokenHash): ?TallyAgent
    {
        return $this->model
            ->newQuery()
            ->where('token_hash', $tokenHash)
            ->first();
    }

    /**
     * Find an agent matching the previous grace-window SHA-256 token hash.
     */
    public function findByPreviousTokenHash(string $tokenHash): ?TallyAgent
    {
        return $this->model
            ->newQuery()
            ->where('previous_token_hash', $tokenHash)
            ->whereNotNull('previous_credentials_expires_at')
            ->where('previous_credentials_expires_at', '>', now())
            ->first();
    }
}
