<?php

namespace OpenTally\BagistoTallySync\Repositories;

use OpenTally\BagistoTallySync\Contracts\TallyQuotation;
use Webkul\Core\Eloquent\Repository;

class TallyQuotationRepository extends Repository
{
    /**
     * Specify the Concord contract class name.
     */
    public function model(): string
    {
        return TallyQuotation::class;
    }
}
