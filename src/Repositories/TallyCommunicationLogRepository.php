<?php

namespace OpenTally\BagistoTallySync\Repositories;

use OpenTally\BagistoTallySync\Contracts\TallyCommunicationLog;
use Webkul\Core\Eloquent\Repository;

class TallyCommunicationLogRepository extends Repository
{
    /**
     * Specify the Concord contract class name.
     */
    public function model(): string
    {
        return TallyCommunicationLog::class;
    }
}
