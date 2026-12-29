<?php

namespace OpenTally\BagistoTallySync\Repositories;

use OpenTally\BagistoTallySync\Contracts\TallySkuMapping;
use Webkul\Core\Eloquent\Repository;

class TallySkuMappingRepository extends Repository
{
    /**
     * Specify the Concord contract class name.
     */
    public function model(): string
    {
        return TallySkuMapping::class;
    }
}
