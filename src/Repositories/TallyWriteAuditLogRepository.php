<?php

namespace OpenTally\BagistoTallySync\Repositories;

use OpenTally\BagistoTallySync\Contracts\TallyWriteAuditLog;
use Webkul\Core\Eloquent\Repository;

class TallyWriteAuditLogRepository extends Repository
{
    /**
     * Specify the Concord contract class name.
     */
    public function model(): string
    {
        return TallyWriteAuditLog::class;
    }
}
