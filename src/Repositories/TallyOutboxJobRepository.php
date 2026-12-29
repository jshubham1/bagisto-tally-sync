<?php

namespace OpenTally\BagistoTallySync\Repositories;

use OpenTally\BagistoTallySync\Contracts\TallyOutboxJob;
use Webkul\Core\Eloquent\Repository;

class TallyOutboxJobRepository extends Repository
{
    /**
     * Specify the Concord contract class name.
     */
    public function model(): string
    {
        return TallyOutboxJob::class;
    }
}
