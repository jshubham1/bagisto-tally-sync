<?php

namespace OpenTally\BagistoTallySync\Support;

use OpenTally\BagistoTallySync\Contracts\TallyCatalogBridgeContract;

class NullTallyCatalogBridge implements TallyCatalogBridgeContract
{
    /**
     * Handle synced Tally stock notifications without external catalog hooks.
     *
     * @param  array<int, int>  $affectedProductIds
     * @param  array<int, string>  $changedAttributes
     */
    public function onStockSynced(int $companyId, array $affectedProductIds, array $changedAttributes = []): void {}
}
