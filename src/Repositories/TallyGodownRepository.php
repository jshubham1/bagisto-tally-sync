<?php

namespace OpenTally\BagistoTallySync\Repositories;

use OpenTally\BagistoTallySync\Contracts\TallyGodown;
use Webkul\Core\Eloquent\Repository;

class TallyGodownRepository extends Repository
{
    /**
     * Specify the Concord contract class name.
     */
    public function model(): string
    {
        return TallyGodown::class;
    }
}
