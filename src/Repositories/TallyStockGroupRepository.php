<?php

namespace OpenTally\BagistoTallySync\Repositories;

use OpenTally\BagistoTallySync\Contracts\TallyStockGroup;
use Webkul\Core\Eloquent\Repository;

class TallyStockGroupRepository extends Repository
{
    /**
     * Specify the Concord contract class name.
     */
    public function model(): string
    {
        return TallyStockGroup::class;
    }
}
