<?php

namespace OpenTally\BagistoTallySync\Repositories;

use OpenTally\BagistoTallySync\Contracts\TallyReportSnapshot;
use Webkul\Core\Eloquent\Repository;

class TallyReportSnapshotRepository extends Repository
{
    /**
     * Specify the Concord contract class name.
     */
    public function model(): string
    {
        return TallyReportSnapshot::class;
    }
}
