<?php

namespace OpenTally\BagistoTallySync\Repositories;

use OpenTally\BagistoTallySync\Contracts\TallyVoucherLedgerEntry;
use Webkul\Core\Eloquent\Repository;

class TallyVoucherLedgerEntryRepository extends Repository
{
    /**
     * Specify the Concord contract class name.
     */
    public function model(): string
    {
        return TallyVoucherLedgerEntry::class;
    }
}
