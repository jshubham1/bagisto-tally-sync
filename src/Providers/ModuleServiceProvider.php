<?php

namespace OpenTally\BagistoTallySync\Providers;

use OpenTally\BagistoTallySync\Models\TallyAdminPreference;
use OpenTally\BagistoTallySync\Models\TallyAgent;
use OpenTally\BagistoTallySync\Models\TallyBackupSnapshot;
use OpenTally\BagistoTallySync\Models\TallyCommunicationLog;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Models\TallyCompanyUserAccess;
use OpenTally\BagistoTallySync\Models\TallyGodown;
use OpenTally\BagistoTallySync\Models\TallyLedger;
use OpenTally\BagistoTallySync\Models\TallyOutboxJob;
use OpenTally\BagistoTallySync\Models\TallyOutstandingBill;
use OpenTally\BagistoTallySync\Models\TallyPairingCode;
use OpenTally\BagistoTallySync\Models\TallyPartyNote;
use OpenTally\BagistoTallySync\Models\TallyQuotation;
use OpenTally\BagistoTallySync\Models\TallyReminderRule;
use OpenTally\BagistoTallySync\Models\TallyReportSnapshot;
use OpenTally\BagistoTallySync\Models\TallySkuMapping;
use OpenTally\BagistoTallySync\Models\TallyStockGroup;
use OpenTally\BagistoTallySync\Models\TallyStockItem;
use OpenTally\BagistoTallySync\Models\TallySyncRun;
use OpenTally\BagistoTallySync\Models\TallyVoucher;
use OpenTally\BagistoTallySync\Models\TallyVoucherLedgerEntry;
use OpenTally\BagistoTallySync\Models\TallyVoucherLine;
use OpenTally\BagistoTallySync\Models\TallyWriteAuditLog;
use Webkul\Core\Providers\CoreModuleServiceProvider;

class ModuleServiceProvider extends CoreModuleServiceProvider
{
    /**
     * Concord models registered for the Tally Sync module.
     *
     * @var array<int, class-string>
     */
    protected $models = [
        TallyAgent::class,
        TallyPairingCode::class,
        TallyCompany::class,
        TallySyncRun::class,
        TallyStockGroup::class,
        TallyGodown::class,
        TallyStockItem::class,
        TallySkuMapping::class,
        TallyLedger::class,
        TallyVoucher::class,
        TallyVoucherLine::class,
        TallyVoucherLedgerEntry::class,
        TallyOutstandingBill::class,
        TallyOutboxJob::class,
        TallyQuotation::class,
        TallyWriteAuditLog::class,
        TallyReportSnapshot::class,
        TallyBackupSnapshot::class,
        TallyAdminPreference::class,
        TallyPartyNote::class,
        TallyReminderRule::class,
        TallyCommunicationLog::class,
        TallyCompanyUserAccess::class,
    ];
}
