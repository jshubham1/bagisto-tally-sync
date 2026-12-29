<?php

namespace OpenTally\BagistoTallySync\Repositories;

use OpenTally\BagistoTallySync\Contracts\TallyBackupSnapshot;
use Webkul\Core\Eloquent\Repository;

class TallyBackupSnapshotRepository extends Repository
{
    /**
     * Specify the Concord contract class name.
     */
    public function model(): string
    {
        return TallyBackupSnapshot::class;
    }
}
