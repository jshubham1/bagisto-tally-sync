<?php

namespace OpenTally\BagistoTallySync\Repositories;

use OpenTally\BagistoTallySync\Contracts\TallyLedger;
use Webkul\Core\Eloquent\Repository;

class TallyLedgerRepository extends Repository
{
    /**
     * Specify the Concord contract class name.
     */
    public function model(): string
    {
        return TallyLedger::class;
    }
}
