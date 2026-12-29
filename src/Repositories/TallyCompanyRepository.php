<?php

namespace OpenTally\BagistoTallySync\Repositories;

use Illuminate\Support\Collection;
use OpenTally\BagistoTallySync\Contracts\TallyCompany as TallyCompanyContract;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use Webkul\Core\Eloquent\Repository;

class TallyCompanyRepository extends Repository
{
    /**
     * Specify the Concord contract class name.
     */
    public function model(): string
    {
        return TallyCompanyContract::class;
    }

    /**
     * Find a synced company by its deterministic identity hash.
     */
    public function findByIdentityHash(string $identityHash): ?TallyCompany
    {
        return $this->model
            ->newQuery()
            ->where('identity_hash', $identityHash)
            ->first();
    }

    /**
     * Find a synced company owned by a specific agent.
     */
    public function findForAgent(int $companyId, int $agentId): ?TallyCompany
    {
        return $this->model
            ->newQuery()
            ->where('id', $companyId)
            ->where('tally_agent_id', $agentId)
            ->first();
    }

    /**
     * Return all companies currently linked to an agent.
     */
    public function listForAgent(int $agentId): Collection
    {
        return $this->model
            ->newQuery()
            ->where('tally_agent_id', $agentId)
            ->orderBy('id')
            ->get();
    }
}
