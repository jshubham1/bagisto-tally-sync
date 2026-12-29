<?php

use Illuminate\Support\Facades\Route;
use OpenTally\BagistoTallySync\Http\Controllers\Api\V1\BackupChunkController;
use OpenTally\BagistoTallySync\Http\Controllers\Api\V1\BackupCompleteController;
use OpenTally\BagistoTallySync\Http\Controllers\Api\V1\BackupDownloadUrlController;
use OpenTally\BagistoTallySync\Http\Controllers\Api\V1\BackupInitController;
use OpenTally\BagistoTallySync\Http\Controllers\Api\V1\BackupStatusController;
use OpenTally\BagistoTallySync\Http\Controllers\Api\V1\CompanyRegisterController;
use OpenTally\BagistoTallySync\Http\Controllers\Api\V1\HeartbeatController;
use OpenTally\BagistoTallySync\Http\Controllers\Api\V1\IngestBalancesController;
use OpenTally\BagistoTallySync\Http\Controllers\Api\V1\IngestMastersController;
use OpenTally\BagistoTallySync\Http\Controllers\Api\V1\IngestReportsController;
use OpenTally\BagistoTallySync\Http\Controllers\Api\V1\IngestVouchersController;
use OpenTally\BagistoTallySync\Http\Controllers\Api\V1\OutboxAckController;
use OpenTally\BagistoTallySync\Http\Controllers\Api\V1\OutboxLeaseController;
use OpenTally\BagistoTallySync\Http\Controllers\Api\V1\PairController;
use OpenTally\BagistoTallySync\Http\Controllers\Api\V1\PublicPdfController;
use OpenTally\BagistoTallySync\Http\Controllers\Api\V1\ReconcileController;
use OpenTally\BagistoTallySync\Http\Controllers\Api\V1\TokenRotateController;
use OpenTally\BagistoTallySync\Http\Middleware\AuthenticateTallyAgent;
use OpenTally\BagistoTallySync\Http\Middleware\DecompressTallyPayload;
use OpenTally\BagistoTallySync\Http\Middleware\HandleSignedLinkErrors;
use OpenTally\BagistoTallySync\Http\Middleware\VerifyTallyHmac;

Route::post('/pair', [PairController::class, 'store'])
    ->middleware('throttle:tally-pair')
    ->name('tally_sync.api.pair');

Route::get('/backups/{uuid}/download', [BackupDownloadUrlController::class, 'download'])
    ->middleware('signed')
    ->name('tally_sync.api.backups.download');

Route::get('/public-pdf/{type}/{id}', [PublicPdfController::class, 'show'])
    ->whereIn('type', ['voucher', 'statement', 'quotation'])
    ->whereNumber('id')
    ->middleware([HandleSignedLinkErrors::class, 'signed'])
    ->name('tally_sync.api.public_pdf');

Route::middleware([
    AuthenticateTallyAgent::class,
    VerifyTallyHmac::class,
    'throttle:tally-backup-chunk',
])->group(function (): void {
    Route::put('/backups/{uuid}/chunks/{index}', [BackupChunkController::class, 'store'])
        ->whereNumber('index')
        ->name('tally_sync.api.backups.chunks.upload');
});

Route::middleware([
    AuthenticateTallyAgent::class,
    VerifyTallyHmac::class,
    DecompressTallyPayload::class,
    'throttle:tally-agent',
])->group(function (): void {
    Route::post('/token/rotate', [TokenRotateController::class, 'store'])
        ->name('tally_sync.api.token.rotate');

    Route::post('/heartbeat', [HeartbeatController::class, 'store'])
        ->name('tally_sync.api.heartbeat');

    Route::post('/companies/register', [CompanyRegisterController::class, 'store'])
        ->name('tally_sync.api.companies.register');

    Route::post('/ingest/masters', [IngestMastersController::class, 'store'])
        ->name('tally_sync.api.ingest.masters');

    Route::post('/ingest/vouchers', [IngestVouchersController::class, 'store'])
        ->name('tally_sync.api.ingest.vouchers');

    Route::post('/ingest/balances', [IngestBalancesController::class, 'store'])
        ->name('tally_sync.api.ingest.balances');

    Route::post('/ingest/reconcile', [ReconcileController::class, 'store'])
        ->name('tally_sync.api.ingest.reconcile');

    Route::post('/ingest/reports', [IngestReportsController::class, 'store'])
        ->name('tally_sync.api.ingest.reports');

    Route::post('/outbox/lease', [OutboxLeaseController::class, 'store'])
        ->name('tally_sync.api.outbox.lease');

    Route::post('/outbox/{jobId}/ack', [OutboxAckController::class, 'store'])
        ->whereNumber('jobId')
        ->name('tally_sync.api.outbox.ack');

    Route::post('/backups/init', [BackupInitController::class, 'store'])
        ->name('tally_sync.api.backups.init');

    Route::get('/backups/{uuid}/status', [BackupStatusController::class, 'show'])
        ->name('tally_sync.api.backups.status');

    Route::post('/backups/{uuid}/complete', [BackupCompleteController::class, 'store'])
        ->name('tally_sync.api.backups.complete');

    Route::get('/backups/{uuid}/download-url', [BackupDownloadUrlController::class, 'show'])
        ->name('tally_sync.api.backups.download_url');
});
