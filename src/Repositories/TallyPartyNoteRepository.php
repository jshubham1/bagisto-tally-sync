<?php

namespace OpenTally\BagistoTallySync\Repositories;

use OpenTally\BagistoTallySync\Contracts\TallyPartyNote;
use Webkul\Core\Eloquent\Repository;

class TallyPartyNoteRepository extends Repository
{
    /**
     * Specify the Concord contract class name.
     */
    public function model(): string
    {
        return TallyPartyNote::class;
    }
}
