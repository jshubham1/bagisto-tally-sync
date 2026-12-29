<?php

namespace OpenTally\BagistoTallySync\Repositories;

use OpenTally\BagistoTallySync\Contracts\TallyOutstandingBill;
use Webkul\Core\Eloquent\Repository;

class TallyOutstandingBillRepository extends Repository
{
    /**
     * Specify the Concord contract class name.
     */
    public function model(): string
    {
        return TallyOutstandingBill::class;
    }
}
