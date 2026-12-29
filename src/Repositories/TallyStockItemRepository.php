<?php

namespace OpenTally\BagistoTallySync\Repositories;

use OpenTally\BagistoTallySync\Contracts\TallyStockItem;
use Webkul\Core\Eloquent\Repository;

class TallyStockItemRepository extends Repository
{
    /**
     * Specify the Concord contract class name.
     */
    public function model(): string
    {
        return TallyStockItem::class;
    }
}
