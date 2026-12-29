<?php

use Illuminate\Support\Facades\Route;
use OpenTally\BagistoTallySync\Http\Controllers\Admin\ApprovalController;
use OpenTally\BagistoTallySync\Http\Controllers\Admin\AuditLogController;
use OpenTally\BagistoTallySync\Http\Controllers\Admin\BackupController;
use OpenTally\BagistoTallySync\Http\Controllers\Admin\CreateVoucherController;
use OpenTally\BagistoTallySync\Http\Controllers\Admin\DashboardController;
use OpenTally\BagistoTallySync\Http\Controllers\Admin\PairingController;
use OpenTally\BagistoTallySync\Http\Controllers\Admin\PartyController;
use OpenTally\BagistoTallySync\Http\Controllers\Admin\PreferenceController;
use OpenTally\BagistoTallySync\Http\Controllers\Admin\QuotationController;
use OpenTally\BagistoTallySync\Http\Controllers\Admin\ReceivableController;
use OpenTally\BagistoTallySync\Http\Controllers\Admin\ReminderController;
use OpenTally\BagistoTallySync\Http\Controllers\Admin\ReportController;
use OpenTally\BagistoTallySync\Http\Controllers\Admin\SettingsController;
use OpenTally\BagistoTallySync\Http\Controllers\Admin\SkuMappingController;
use OpenTally\BagistoTallySync\Http\Controllers\Admin\StockController;
use OpenTally\BagistoTallySync\Http\Controllers\Admin\TeamAccessController;
use OpenTally\BagistoTallySync\Http\Controllers\Admin\VoucherController;

Route::get('/', [DashboardController::class, 'index'])
    ->name('admin.tally_sync.dashboard.index');

Route::get('/dashboard/stats', [DashboardController::class, 'stats'])
    ->name('admin.tally_sync.dashboard.stats');

Route::post('/preferences/locale', [PreferenceController::class, 'updateLocale'])
    ->name('admin.tally_sync.preferences.locale');

Route::post('/preferences/company', [PreferenceController::class, 'updateCompany'])
    ->name('admin.tally_sync.preferences.company');

Route::get('/setup', [PairingController::class, 'index'])
    ->name('admin.tally_sync.setup.index');

Route::get('/setup/status', [PairingController::class, 'status'])
    ->name('admin.tally_sync.setup.status');

Route::post('/setup/pair-code', [PairingController::class, 'generateCode'])
    ->name('admin.tally_sync.setup.pair_code');

Route::post('/setup/force-sync', [PairingController::class, 'forceSync'])
    ->name('admin.tally_sync.setup.force_sync');

Route::get('/setup/sync-runs', [PairingController::class, 'syncRuns'])
    ->name('admin.tally_sync.setup.sync_runs');

Route::post('/setup/policy', [PairingController::class, 'updatePolicy'])
    ->name('admin.tally_sync.setup.policy');

Route::post('/setup/agents/{agentId}/rotate-token', [PairingController::class, 'rotateToken'])
    ->whereNumber('agentId')
    ->name('admin.tally_sync.setup.rotate_token');

Route::post('/setup/agents/{agentId}/revoke', [PairingController::class, 'revokeAgent'])
    ->whereNumber('agentId')
    ->name('admin.tally_sync.setup.revoke_agent');

Route::get('/settings', [SettingsController::class, 'index'])
    ->name('admin.tally_sync.settings.index');

Route::post('/settings', [SettingsController::class, 'update'])
    ->name('admin.tally_sync.settings.update');

Route::delete('/companies/{companyId}/purge', [SettingsController::class, 'purgeCompany'])
    ->whereNumber('companyId')
    ->name('admin.tally_sync.companies.purge');

Route::get('/vouchers', [VoucherController::class, 'index'])
    ->name('admin.tally_sync.vouchers.index');

Route::get('/vouchers/create/compose', [CreateVoucherController::class, 'create'])
    ->name('admin.tally_sync.vouchers.create');

Route::post('/vouchers/create/preview', [CreateVoucherController::class, 'preview'])
    ->name('admin.tally_sync.vouchers.preview');

Route::post('/vouchers/create/store', [CreateVoucherController::class, 'store'])
    ->name('admin.tally_sync.vouchers.store');

Route::get('/vouchers/{id}', [VoucherController::class, 'show'])
    ->whereNumber('id')
    ->name('admin.tally_sync.vouchers.view');

Route::get('/vouchers/{id}/pdf', [VoucherController::class, 'pdf'])
    ->whereNumber('id')
    ->name('admin.tally_sync.vouchers.pdf');

Route::get('/vouchers/{id}/thermal', [VoucherController::class, 'thermal'])
    ->whereNumber('id')
    ->name('admin.tally_sync.vouchers.thermal');

Route::get('/vouchers/{id}/eway-json', [VoucherController::class, 'ewayJson'])
    ->whereNumber('id')
    ->name('admin.tally_sync.vouchers.eway_json');

Route::post('/vouchers/{id}/share', [VoucherController::class, 'share'])
    ->whereNumber('id')
    ->name('admin.tally_sync.vouchers.share');

Route::post('/vouchers/{id}/cancel', [VoucherController::class, 'cancel'])
    ->whereNumber('id')
    ->name('admin.tally_sync.vouchers.cancel');

Route::post('/vouchers/{id}/cancel-external', [VoucherController::class, 'cancelExternal'])
    ->whereNumber('id')
    ->name('admin.tally_sync.vouchers.cancel_external');

Route::get('/quotations', [QuotationController::class, 'index'])
    ->name('admin.tally_sync.quotations.index');

Route::post('/quotations', [QuotationController::class, 'store'])
    ->name('admin.tally_sync.quotations.store');

Route::get('/quotations/{id}', [QuotationController::class, 'show'])
    ->whereNumber('id')
    ->name('admin.tally_sync.quotations.view');

Route::put('/quotations/{id}', [QuotationController::class, 'update'])
    ->whereNumber('id')
    ->name('admin.tally_sync.quotations.update');

Route::get('/quotations/{id}/pdf', [QuotationController::class, 'pdf'])
    ->whereNumber('id')
    ->name('admin.tally_sync.quotations.pdf');

Route::post('/quotations/{id}/share', [QuotationController::class, 'share'])
    ->whereNumber('id')
    ->name('admin.tally_sync.quotations.share');

Route::post('/quotations/{id}/convert', [QuotationController::class, 'convert'])
    ->whereNumber('id')
    ->name('admin.tally_sync.quotations.convert');

Route::post('/quotations/{id}/cancel', [QuotationController::class, 'cancel'])
    ->whereNumber('id')
    ->name('admin.tally_sync.quotations.cancel');

Route::get('/approvals', [ApprovalController::class, 'index'])
    ->name('admin.tally_sync.approvals.index');

Route::post('/approvals/{jobId}/approve', [ApprovalController::class, 'approve'])
    ->whereNumber('jobId')
    ->name('admin.tally_sync.approvals.approve');

Route::post('/approvals/{jobId}/reject', [ApprovalController::class, 'reject'])
    ->whereNumber('jobId')
    ->name('admin.tally_sync.approvals.reject');

Route::post('/approvals/{jobId}/retry', [ApprovalController::class, 'retry'])
    ->whereNumber('jobId')
    ->name('admin.tally_sync.approvals.retry');

Route::get('/reports', [ReportController::class, 'index'])
    ->name('admin.tally_sync.reports.index');

Route::get('/reports/view/{reportType}', [ReportController::class, 'show'])
    ->name('admin.tally_sync.reports.show');

Route::get('/reports/export/{reportType}', [ReportController::class, 'export'])
    ->name('admin.tally_sync.reports.export');

Route::post('/reports/refresh', [ReportController::class, 'refresh'])
    ->name('admin.tally_sync.reports.refresh');

Route::get('/stock', [StockController::class, 'index'])
    ->name('admin.tally_sync.stock.index');

Route::get('/stock/mapping', [SkuMappingController::class, 'index'])
    ->name('admin.tally_sync.stock.mapping.index');

Route::post('/stock/mapping', [SkuMappingController::class, 'store'])
    ->name('admin.tally_sync.stock.mapping.store');

Route::delete('/stock/mapping/{mappingId}', [SkuMappingController::class, 'destroy'])
    ->whereNumber('mappingId')
    ->name('admin.tally_sync.stock.mapping.destroy');

Route::post('/stock/mapping/sync', [SkuMappingController::class, 'sync'])
    ->name('admin.tally_sync.stock.mapping.sync');

Route::post('/stock/mapping/price-override', [SkuMappingController::class, 'priceOverride'])
    ->name('admin.tally_sync.stock.price_override');

Route::get('/stock/{itemId}/movement', [StockController::class, 'movement'])
    ->whereNumber('itemId')
    ->name('admin.tally_sync.stock.movement');

Route::get('/parties', [PartyController::class, 'index'])
    ->name('admin.tally_sync.parties.index');

Route::get('/parties/{ledgerId}', [PartyController::class, 'show'])
    ->whereNumber('ledgerId')
    ->name('admin.tally_sync.parties.view');

Route::get('/parties/{ledgerId}/statement', [PartyController::class, 'statement'])
    ->whereNumber('ledgerId')
    ->name('admin.tally_sync.parties.statement');

Route::post('/parties/{ledgerId}/notes', [PartyController::class, 'storeNote'])
    ->whereNumber('ledgerId')
    ->name('admin.tally_sync.parties.notes.store');

Route::post('/parties/{ledgerId}/favourite', [PartyController::class, 'toggleFavourite'])
    ->whereNumber('ledgerId')
    ->name('admin.tally_sync.parties.favourite');

Route::get('/receivables', [ReceivableController::class, 'index'])
    ->name('admin.tally_sync.receivables.index');

Route::get('/reminders', [ReminderController::class, 'index'])
    ->name('admin.tally_sync.reminders.index');

Route::post('/reminders/send', [ReminderController::class, 'send'])
    ->name('admin.tally_sync.reminders.send');

Route::post('/reminders/rules', [ReminderController::class, 'storeRule'])
    ->name('admin.tally_sync.reminders.rules.store');

Route::put('/reminders/rules/{ruleId}', [ReminderController::class, 'update'])
    ->whereNumber('ruleId')
    ->name('admin.tally_sync.reminders.rules.update');

Route::match(['post', 'patch'], '/reminders/rules/{ruleId}/toggle', [ReminderController::class, 'toggle'])
    ->whereNumber('ruleId')
    ->name('admin.tally_sync.reminders.rules.toggle');

Route::delete('/reminders/rules/{ruleId}', [ReminderController::class, 'destroyRule'])
    ->whereNumber('ruleId')
    ->name('admin.tally_sync.reminders.rules.destroy');

Route::get('/backups', [BackupController::class, 'index'])
    ->name('admin.tally_sync.backups.index');

Route::get('/backups/recovery-card', [BackupController::class, 'recoveryCard'])
    ->name('admin.tally_sync.backups.recovery_card');

Route::post('/backups/trigger', [BackupController::class, 'trigger'])
    ->name('admin.tally_sync.backups.trigger');

Route::post('/backups/policy', [BackupController::class, 'updatePolicy'])
    ->name('admin.tally_sync.backups.policy');

Route::get('/backups/{uuid}/download', [BackupController::class, 'download'])
    ->name('admin.tally_sync.backups.download');

Route::post('/backups/{uuid}/pin', [BackupController::class, 'pin'])
    ->name('admin.tally_sync.backups.pin');

Route::post('/backups/{uuid}/share', [BackupController::class, 'share'])
    ->name('admin.tally_sync.backups.share');

Route::get('/audit-logs', [AuditLogController::class, 'index'])
    ->name('admin.tally_sync.audit_logs.index');

Route::get('/audit-logs/{id}/xml', [AuditLogController::class, 'decryptXml'])
    ->whereNumber('id')
    ->name('admin.tally_sync.audit_logs.xml');

Route::get('/team-access', [TeamAccessController::class, 'index'])
    ->name('admin.tally_sync.team_access.index');

Route::post('/team-access', [TeamAccessController::class, 'update'])
    ->name('admin.tally_sync.team_access.update');

Route::delete('/team-access/{accessId}', [TeamAccessController::class, 'destroy'])
    ->whereNumber('accessId')
    ->name('admin.tally_sync.team_access.destroy');
