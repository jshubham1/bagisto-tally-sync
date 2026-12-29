<?php

namespace OpenTally\BagistoTallySync\Repositories;

use OpenTally\BagistoTallySync\Contracts\TallyReminderRule;
use Webkul\Core\Eloquent\Repository;

class TallyReminderRuleRepository extends Repository
{
    /**
     * Specify the Concord contract class name.
     */
    public function model(): string
    {
        return TallyReminderRule::class;
    }
}
