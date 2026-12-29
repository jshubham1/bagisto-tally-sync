<?php

namespace OpenTally\BagistoTallySync\DataGrids;

use OpenTally\BagistoTallySync\Http\Middleware\CheckCompanyPermission;
use OpenTally\BagistoTallySync\Models\TallyCompanyUserAccess;
use Webkul\DataGrid\DataGrid;

abstract class BaseTallyDataGrid extends DataGrid
{
    /**
     * Resolve the authorized active Tally company identifier for scoping grid queries.
     */
    protected function resolveCompanyId(): int
    {
        $attrId = request()->attributes->get('tally_active_company_id');

        if (
            is_numeric($attrId)
            && (int) $attrId > 0
        ) {
            return (int) $attrId;
        }

        $inputId = request()->input('company_id') ?? request()->input('tally_company_id');

        if (
            is_numeric($inputId)
            && (int) $inputId > 0
        ) {
            return (int) $inputId;
        }

        $sessionId = request()->hasSession()
            ? request()->session()->get('tally_active_company_id')
            : null;

        if (
            is_numeric($sessionId)
            && (int) $sessionId > 0
        ) {
            return (int) $sessionId;
        }

        return 0;
    }

    /**
     * Resolve the active non-super-admin company RBAC assignment for scoping DataGrid output.
     */
    protected function resolveCompanyAccess(): ?TallyCompanyUserAccess
    {
        return CheckCompanyPermission::resolveActiveAccess(request());
    }
}
