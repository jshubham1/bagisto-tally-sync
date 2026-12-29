<?php

namespace OpenTally\BagistoTallySync\Contracts;

interface TallyCatalogBridgeContract
{
    /**
     * React to synced Tally stock changes for mapped catalog products.
     *
     * @param  array<int, int>  $affectedProductIds
     * @param  array<int, string>  $changedAttributes
     */
    public function onStockSynced(int $companyId, array $affectedProductIds, array $changedAttributes = []): void;
}
