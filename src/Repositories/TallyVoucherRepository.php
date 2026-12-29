<?php

namespace OpenTally\BagistoTallySync\Repositories;

use OpenTally\BagistoTallySync\Contracts\TallyVoucher;
use Webkul\Core\Eloquent\Repository;

class TallyVoucherRepository extends Repository
{
    /**
     * Specify the Concord contract class name.
     */
    public function model(): string
    {
        return TallyVoucher::class;
    }
}
