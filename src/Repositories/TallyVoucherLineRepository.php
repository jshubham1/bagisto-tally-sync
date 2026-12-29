<?php

namespace OpenTally\BagistoTallySync\Repositories;

use OpenTally\BagistoTallySync\Contracts\TallyVoucherLine;
use Webkul\Core\Eloquent\Repository;

class TallyVoucherLineRepository extends Repository
{
    /**
     * Specify the Concord contract class name.
     */
    public function model(): string
    {
        return TallyVoucherLine::class;
    }
}
