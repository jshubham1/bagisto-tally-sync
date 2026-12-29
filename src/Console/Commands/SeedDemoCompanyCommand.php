<?php

namespace OpenTally\BagistoTallySync\Console\Commands;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyUserAccessRepository;
use OpenTally\BagistoTallySync\Services\AnalyticsService;
use OpenTally\BagistoTallySync\Services\BackupService;
use OpenTally\BagistoTallySync\Support\GstValidator;

class SeedDemoCompanyCommand extends Command
{
    /**
     * Deterministic company GUID assigned to the seeded Sandbox demo company.
     *
     * @var string
     */
    public const DEMO_COMPANY_GUID = 'ot-demo-sandbox-company-001';

    /**
     * Deterministic Tally folder number assigned to the Sandbox demo company.
     *
     * @var string
     */
    public const DEMO_COMPANY_NUMBER = '900001';

    /**
     * Display name for the vendor-neutral Sandbox demo company.
     *
     * @var string
     */
    public const DEMO_COMPANY_NAME = 'Apex Architectural Supplies Pvt Ltd — SANDBOX';

    /**
     * Deterministic UUID for the verified Sandbox backup snapshot.
     *
     * @var string
     */
    public const DEMO_BACKUP_UUID = '00000000-0000-4000-8000-000000000001';

    /**
     * Deterministic token seed hashed for the online Sandbox connector agent.
     *
     * @var string
     */
    protected const DEMO_AGENT_TOKEN_SEED = 'ot-demo-sandbox-agent-token-001';

    /**
     * Deterministic name for the seeded Sandbox auto-reminder rule.
     *
     * @var string
     */
    protected const DEMO_REMINDER_RULE_NAME = 'Sandbox Overdue 7d WhatsApp Follow-Up';

    /**
     * Storage disk used for Sandbox demo backup artifacts to avoid touching cloud buckets.
     *
     * @var string
     */
    protected const DEMO_BACKUP_DISK = 'private';

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'tally-sync:seed-demo {--clean : Remove all seeded Sandbox demo company rows and artifacts}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Seed an idempotent vendor-neutral Sandbox Tally company for demos and training, or clean it with --clean.';

    /**
     * Execute the console command.
     */
    public function handle(
        TallyCompanyRepository $companyRepository,
        TallyCompanyUserAccessRepository $accessRepository,
        AnalyticsService $analyticsService,
        BackupService $backupService,
    ): int {
        if ((bool) $this->option('clean')) {
            return $this->cleanDemoCompany($companyRepository, $backupService);
        }

        $now = now();

        $today = Carbon::now('Asia/Kolkata')->startOfDay();

        $fy = $analyticsService->resolveIndianFyRange(null, null, null, $today);

        $companyGstin = $this->buildValidGstin('08AABCA4123D1Z');

        $debtorIntraGstin = $this->buildValidGstin('08AAACH7412K1Z');

        $debtorInterGstin = $this->buildValidGstin('27AABCS8521N1Z');

        $creditorInterGstin = $this->buildValidGstin('07AAACK9632M1Z');

        $backupBlob = $this->demoBackupPayload();

        $backupPath = $this->demoBackupStoragePath();

        Storage::disk(self::DEMO_BACKUP_DISK)->put($backupPath, $backupBlob);

        $result = DB::transaction(function () use (
            $companyRepository,
            $accessRepository,
            $now,
            $today,
            $fy,
            $companyGstin,
            $debtorIntraGstin,
            $debtorInterGstin,
            $creditorInterGstin,
            $backupBlob,
            $backupPath,
        ): array {
            $agentId = $this->seedAgent($now);

            $company = $this->seedCompany($companyRepository, $agentId, $companyGstin, $fy, $now);

            $companyId = (int) $company->id;

            $this->seedSyncRun($companyId, $agentId, $now);

            $this->seedGodowns($companyId, $now);

            $this->seedStockGroups($companyId, $now);

            $this->seedStockItems($companyId, $now);

            $this->seedLedgers(
                $companyId,
                $debtorIntraGstin,
                $debtorInterGstin,
                $creditorInterGstin,
                $now
            );

            $this->seedVouchers(
                $companyId,
                $today,
                $fy,
                $debtorIntraGstin,
                $debtorInterGstin,
                $creditorInterGstin,
                $now
            );

            $this->seedOutstandingBills($companyId, $today, $now);

            $this->seedReportSnapshots($companyId, $fy, $now);

            $this->seedQuotations($companyId, $today, $debtorIntraGstin, $debtorInterGstin, $now);

            $this->seedReminderRule($companyId, $now);

            $this->seedBackupSnapshot($companyId, $agentId, $backupPath, $backupBlob, $now);

            $grantedAdmins = $this->seedAdminAccess($accessRepository, $companyId);

            return [
                'company_id' => $companyId,
                'agent_id' => $agentId,
                'granted_admins' => $grantedAdmins,
            ];
        });

        $this->info(
            sprintf(
                'Seeded Sandbox demo company #%d (%s) with agent #%d and owner access for %d admin(s).',
                $result['company_id'],
                self::DEMO_COMPANY_NAME,
                $result['agent_id'],
                $result['granted_admins']
            )
        );

        return self::SUCCESS;
    }

    /**
     * Remove the seeded Sandbox company, its verified backup snapshot, blob artifact, and demo agent.
     */
    protected function cleanDemoCompany(
        TallyCompanyRepository $companyRepository,
        BackupService $backupService,
    ): int {
        $companies = $companyRepository->getModel()
            ->newQuery()
            ->where('company_guid', self::DEMO_COMPANY_GUID)
            ->get();

        $purgedCompanies = 0;

        $purgedSnapshots = 0;

        foreach ($companies as $company) {
            $purgeResult = $backupService->purgeCompanyWithBackups($company);

            $purgedCompanies++;

            $purgedSnapshots += (int) $purgeResult['purged_snapshots'];
        }

        $demoBlobPath = $this->demoBackupStoragePath();

        if (Storage::disk(self::DEMO_BACKUP_DISK)->exists($demoBlobPath)) {
            Storage::disk(self::DEMO_BACKUP_DISK)->delete($demoBlobPath);
        }

        $agentTokenHash = hash('sha256', self::DEMO_AGENT_TOKEN_SEED);

        $deletedAgents = 0;

        $agent = DB::table('tally_agents')
            ->where('token_hash', $agentTokenHash)
            ->first(['id']);

        if ($agent !== null) {
            $stillLinked = DB::table('tally_companies')
                ->where('tally_agent_id', (int) $agent->id)
                ->exists();

            if (! $stillLinked) {
                $deletedAgents = DB::table('tally_agents')
                    ->where('id', (int) $agent->id)
                    ->delete();
            }
        }

        if (
            $purgedCompanies === 0
            && $deletedAgents === 0
        ) {
            $this->info('No Sandbox demo company found; nothing to clean.');

            return self::SUCCESS;
        }

        $this->info(
            sprintf(
                'Cleaned %d Sandbox demo company record(s), %d backup snapshot(s), and %d demo agent(s).',
                $purgedCompanies,
                $purgedSnapshots,
                $deletedAgents
            )
        );

        return self::SUCCESS;
    }

    /**
     * Upsert the online Sandbox demo connector agent and return its primary key.
     */
    protected function seedAgent(Carbon $now): int
    {
        $tokenHash = hash('sha256', self::DEMO_AGENT_TOKEN_SEED);

        $firstAdminId = DB::table('admins')->orderBy('id')->value('id');

        DB::table('tally_agents')->upsert(
            [
                [
                    'name' => 'Sandbox Demo Connector PC',
                    'machine_name' => 'SANDBOX-DEMO-PC',
                    'os_version' => 'Windows 11 Pro 24H2',
                    'agent_version' => '1.1.0-demo',
                    'tally_app_name' => 'TallyPrime',
                    'tally_version' => '4.1',
                    'tally_edition' => 'Gold',
                    'is_educational_mode' => false,
                    'token_hash' => $tokenHash,
                    'hmac_secret_encrypted' => Crypt::encryptString('ot-demo-sandbox-hmac-secret-001'),
                    'status' => 'online',
                    'diagnostics_json' => json_encode([
                        'cloud_ok' => true,
                        'tally_running' => true,
                        'port_9000_ok' => true,
                        'company_loaded' => true,
                        'active_company' => self::DEMO_COMPANY_NAME,
                    ], JSON_THROW_ON_ERROR),
                    'last_heartbeat_at' => $now,
                    'last_ip' => '127.0.0.1',
                    'created_by_admin_id' => $firstAdminId !== null ? (int) $firstAdminId : null,
                    'revoked_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            ],
            ['token_hash'],
            [
                'name',
                'machine_name',
                'os_version',
                'agent_version',
                'tally_app_name',
                'tally_version',
                'tally_edition',
                'is_educational_mode',
                'status',
                'diagnostics_json',
                'last_heartbeat_at',
                'last_ip',
                'revoked_at',
                'updated_at',
            ]
        );

        return (int) DB::table('tally_agents')
            ->where('token_hash', $tokenHash)
            ->value('id');
    }

    /**
     * Upsert the Sandbox demo Tally company record and return the resolved model.
     *
     * @param  array{from: string, to: string, fy_label: string}  $fy
     */
    protected function seedCompany(
        TallyCompanyRepository $companyRepository,
        int $agentId,
        string $companyGstin,
        array $fy,
        Carbon $now,
    ): TallyCompany {
        $identityHash = hash('sha256', self::DEMO_COMPANY_GUID.'|'.self::DEMO_COMPANY_NUMBER);

        $writePolicy = (array) config('tally-sync.default_write_policy', []);

        $backupPolicy = (array) config('tally-sync.default_backup_policy', []);

        $settings = [
            'upi_vpa' => 'apex.sandbox@icici',
            'default_sales_ledger_guid' => 'ot-demo-led-sales',
            'default_purchase_ledger_guid' => 'ot-demo-led-purchase',
            'default_cgst_ledger_guid' => 'ot-demo-led-cgst',
            'default_sgst_ledger_guid' => 'ot-demo-led-sgst',
            'default_igst_ledger_guid' => 'ot-demo-led-igst',
            'default_bank_ledger_guid' => 'ot-demo-led-bank',
            'default_godown_guid' => 'ot-demo-gd-main',
        ];

        DB::table('tally_companies')->upsert(
            [
                [
                    'tally_agent_id' => $agentId,
                    'identity_hash' => $identityHash,
                    'company_guid' => self::DEMO_COMPANY_GUID,
                    'company_number' => self::DEMO_COMPANY_NUMBER,
                    'name' => self::DEMO_COMPANY_NAME,
                    'formal_name' => 'Apex Architectural Supplies Private Limited',
                    'gstin' => $companyGstin,
                    'state_name' => 'Rajasthan',
                    'books_from' => $fy['from'],
                    'starting_from' => $fy['from'],
                    'ending_at' => $fy['to'],
                    'last_voucher_date' => $now->format('Y-m-d'),
                    'min_writable_date' => null,
                    'is_edit_log_enabled' => true,
                    'is_sandbox' => true,
                    'auto_sync_stock' => false,
                    'auto_sync_hsn_gst' => false,
                    'auto_sync_price' => false,
                    'sync_enabled' => true,
                    'last_master_alter_id' => 420,
                    'last_voucher_alter_id' => 1085,
                    'last_synced_at' => $now,
                    'last_reconciled_at' => $now,
                    'units_json' => json_encode(['NOS', 'SET', 'PAIR', 'BOX', 'MTR'], JSON_THROW_ON_ERROR),
                    'voucher_numbering_json' => json_encode([
                        'Sales' => ['method' => 'Automatic (Manual Override)', 'prevent_duplicates' => true],
                        'Purchase' => ['method' => 'Automatic', 'prevent_duplicates' => true],
                    ], JSON_THROW_ON_ERROR),
                    'write_policy_json' => json_encode($writePolicy, JSON_THROW_ON_ERROR),
                    'backup_policy_json' => json_encode($backupPolicy, JSON_THROW_ON_ERROR),
                    'settings_json' => json_encode($settings, JSON_THROW_ON_ERROR),
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            ],
            ['identity_hash'],
            [
                'tally_agent_id',
                'company_guid',
                'company_number',
                'name',
                'formal_name',
                'gstin',
                'state_name',
                'books_from',
                'starting_from',
                'ending_at',
                'last_voucher_date',
                'is_edit_log_enabled',
                'is_sandbox',
                'sync_enabled',
                'last_master_alter_id',
                'last_voucher_alter_id',
                'last_synced_at',
                'last_reconciled_at',
                'units_json',
                'voucher_numbering_json',
                'write_policy_json',
                'backup_policy_json',
                'settings_json',
                'updated_at',
            ]
        );

        return $companyRepository->findByIdentityHash($identityHash);
    }

    /**
     * Upsert a completed Sandbox sync run entry for the Setup & Connector console.
     */
    protected function seedSyncRun(int $companyId, int $agentId, Carbon $now): void
    {
        $idempotencyKey = 'ot-demo-sandbox-sync-run-001';

        DB::table('tally_sync_runs')->upsert(
            [
                [
                    'tally_company_id' => $companyId,
                    'tally_agent_id' => $agentId,
                    'idempotency_key' => $idempotencyKey,
                    'payload_hash' => hash('sha256', $idempotencyKey),
                    'sync_batch_id' => 'ot-demo-batch-001',
                    'chunk_index' => 0,
                    'total_chunks' => 1,
                    'run_type' => 'masters',
                    'status' => 'completed',
                    'rows_received' => 23,
                    'rows_upserted' => 23,
                    'rows_deleted' => 0,
                    'alter_id_from' => 1,
                    'alter_id_to' => 420,
                    'duration_ms' => 185,
                    'error_summary' => null,
                    'started_at' => $now->copy()->subSeconds(2),
                    'finished_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            ],
            ['idempotency_key'],
            [
                'tally_company_id',
                'tally_agent_id',
                'status',
                'rows_received',
                'rows_upserted',
                'alter_id_to',
                'duration_ms',
                'started_at',
                'finished_at',
                'updated_at',
            ]
        );
    }

    /**
     * Upsert the two Sandbox godowns: Main Showroom and Industrial Warehouse.
     */
    protected function seedGodowns(int $companyId, Carbon $now): void
    {
        $rows = [
            [
                'tally_company_id' => $companyId,
                'tally_guid' => 'ot-demo-gd-main',
                'master_id' => 101,
                'alter_id' => 101,
                'name' => 'Main Showroom',
                'parent_name' => 'Primary',
                'inventory_source_id' => null,
                'sync_to_bagisto' => true,
                'deleted_in_tally_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'tally_company_id' => $companyId,
                'tally_guid' => 'ot-demo-gd-warehouse',
                'master_id' => 102,
                'alter_id' => 102,
                'name' => 'Industrial Warehouse',
                'parent_name' => 'Primary',
                'inventory_source_id' => null,
                'sync_to_bagisto' => true,
                'deleted_in_tally_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ];

        DB::table('tally_godowns')->upsert(
            $rows,
            ['tally_company_id', 'tally_guid'],
            ['master_id', 'alter_id', 'name', 'parent_name', 'sync_to_bagisto', 'deleted_in_tally_at', 'updated_at']
        );
    }

    /**
     * Upsert the three Sandbox architectural hardware stock groups.
     */
    protected function seedStockGroups(int $companyId, Carbon $now): void
    {
        $rows = [
            [
                'tally_company_id' => $companyId,
                'tally_guid' => 'ot-demo-sg-locks',
                'master_id' => 201,
                'alter_id' => 201,
                'name' => 'Architectural Locks',
                'parent_name' => 'Primary',
                'parent_guid' => null,
                'hsn_code' => '830140',
                'gst_rate' => '18.00',
                'deleted_in_tally_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'tally_company_id' => $companyId,
                'tally_guid' => 'ot-demo-sg-handles',
                'master_id' => 202,
                'alter_id' => 202,
                'name' => 'Door Handles & Pulls',
                'parent_name' => 'Primary',
                'parent_guid' => null,
                'hsn_code' => '83024110',
                'gst_rate' => '18.00',
                'deleted_in_tally_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'tally_company_id' => $companyId,
                'tally_guid' => 'ot-demo-sg-hinges',
                'master_id' => 203,
                'alter_id' => 203,
                'name' => 'Concealed Hinges & Closers',
                'parent_name' => 'Primary',
                'parent_guid' => null,
                'hsn_code' => '83021010',
                'gst_rate' => '18.00',
                'deleted_in_tally_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ];

        DB::table('tally_stock_groups')->upsert(
            $rows,
            ['tally_company_id', 'tally_guid'],
            ['master_id', 'alter_id', 'name', 'parent_name', 'hsn_code', 'gst_rate', 'deleted_in_tally_at', 'updated_at']
        );
    }

    /**
     * Upsert eight realistic hardware stock items including negative, low, out-of-stock, and slow-moving SKUs.
     */
    protected function seedStockItems(int $companyId, Carbon $now): void
    {
        $items = [
            [
                'tally_guid' => 'ot-demo-si-01',
                'master_id' => 301,
                'name' => 'SS 304 Mortise Lock Set 60mm',
                'part_no' => 'OT-ML-304-60',
                'stock_group_name' => 'Architectural Locks',
                'stock_group_guid' => 'ot-demo-sg-locks',
                'category_name' => 'Mortise Hardware',
                'base_unit' => 'SET',
                'reorder_level' => '20.0000',
                'min_order_qty' => '25.0000',
                'hsn_code' => '830140',
                'gst_rate' => '18.00',
                'opening_qty' => '110.0000',
                'closing_qty' => '85.0000',
                'closing_rate' => '1250.0000',
                'closing_qty_display' => '85 SET',
                'closing_value' => '106250.00',
                'standard_cost' => '1180.0000',
                'standard_price' => '1650.0000',
                'godowns' => ['Main Showroom' => 45, 'Industrial Warehouse' => 40],
            ],
            [
                'tally_guid' => 'ot-demo-si-02',
                'master_id' => 302,
                'name' => 'Smart Fingerprint Rim Lock',
                'part_no' => 'OT-SL-BIO-01',
                'stock_group_name' => 'Architectural Locks',
                'stock_group_guid' => 'ot-demo-sg-locks',
                'category_name' => 'Smart Access',
                'base_unit' => 'NOS',
                'reorder_level' => '10.0000',
                'min_order_qty' => '10.0000',
                'hsn_code' => '830140',
                'gst_rate' => '18.00',
                'opening_qty' => '12.0000',
                'closing_qty' => '6.0000',
                'closing_rate' => '6400.0000',
                'closing_qty_display' => '6 NOS',
                'closing_value' => '38400.00',
                'standard_cost' => '6100.0000',
                'standard_price' => '8200.0000',
                'godowns' => ['Main Showroom' => 4, 'Industrial Warehouse' => 2],
            ],
            [
                'tally_guid' => 'ot-demo-si-03',
                'master_id' => 303,
                'name' => 'Brass Pin Cylinder 70mm Satin',
                'part_no' => 'OT-CY-BR-70',
                'stock_group_name' => 'Architectural Locks',
                'stock_group_guid' => 'ot-demo-sg-locks',
                'category_name' => 'Cylinders',
                'base_unit' => 'NOS',
                'reorder_level' => '15.0000',
                'min_order_qty' => '30.0000',
                'hsn_code' => '830160',
                'gst_rate' => '18.00',
                'opening_qty' => '10.0000',
                'closing_qty' => '-4.0000',
                'closing_rate' => '480.0000',
                'closing_qty_display' => '-4 NOS',
                'closing_value' => '-1920.00',
                'standard_cost' => '450.0000',
                'standard_price' => '680.0000',
                'godowns' => ['Main Showroom' => -4, 'Industrial Warehouse' => 0],
            ],
            [
                'tally_guid' => 'ot-demo-si-04',
                'master_id' => 304,
                'name' => 'PVD Rose Gold Pull Handle 600mm',
                'part_no' => 'OT-PH-RG-600',
                'stock_group_name' => 'Door Handles & Pulls',
                'stock_group_guid' => 'ot-demo-sg-handles',
                'category_name' => 'Entrance Pulls',
                'base_unit' => 'PAIR',
                'reorder_level' => '12.0000',
                'min_order_qty' => '15.0000',
                'hsn_code' => '83024110',
                'gst_rate' => '18.00',
                'opening_qty' => '48.0000',
                'closing_qty' => '34.0000',
                'closing_rate' => '1850.0000',
                'closing_qty_display' => '34 PAIR',
                'closing_value' => '62900.00',
                'standard_cost' => '1720.0000',
                'standard_price' => '2500.0000',
                'godowns' => ['Main Showroom' => 14, 'Industrial Warehouse' => 20],
            ],
            [
                'tally_guid' => 'ot-demo-si-05',
                'master_id' => 305,
                'name' => 'Matte Black Lever Handle On Rose',
                'part_no' => 'OT-LH-MB-01',
                'stock_group_name' => 'Door Handles & Pulls',
                'stock_group_guid' => 'ot-demo-sg-handles',
                'category_name' => 'Lever Handles',
                'base_unit' => 'SET',
                'reorder_level' => '15.0000',
                'min_order_qty' => '20.0000',
                'hsn_code' => '83024110',
                'gst_rate' => '18.00',
                'opening_qty' => '24.0000',
                'closing_qty' => '8.0000',
                'closing_rate' => '920.0000',
                'closing_qty_display' => '8 SET',
                'closing_value' => '7360.00',
                'standard_cost' => '880.0000',
                'standard_price' => '1250.0000',
                'godowns' => ['Main Showroom' => 5, 'Industrial Warehouse' => 3],
            ],
            [
                'tally_guid' => 'ot-demo-si-06',
                'master_id' => 306,
                'name' => 'Antique Brass Cabinet Knob 32mm',
                'part_no' => 'OT-CK-AB-32',
                'stock_group_name' => 'Door Handles & Pulls',
                'stock_group_guid' => 'ot-demo-sg-handles',
                'category_name' => 'Furniture Knobs',
                'base_unit' => 'NOS',
                'reorder_level' => '30.0000',
                'min_order_qty' => '50.0000',
                'hsn_code' => '83024200',
                'gst_rate' => '18.00',
                'opening_qty' => '140.0000',
                'closing_qty' => '140.0000',
                'closing_rate' => '165.0000',
                'closing_qty_display' => '140 NOS',
                'closing_value' => '23100.00',
                'standard_cost' => '155.0000',
                'standard_price' => '245.0000',
                'godowns' => ['Main Showroom' => 40, 'Industrial Warehouse' => 100],
            ],
            [
                'tally_guid' => 'ot-demo-si-07',
                'master_id' => 307,
                'name' => 'Hydraulic Soft-Close Hinge 110 Deg',
                'part_no' => 'OT-HG-SC-110',
                'stock_group_name' => 'Concealed Hinges & Closers',
                'stock_group_guid' => 'ot-demo-sg-hinges',
                'category_name' => 'Cabinet Hinges',
                'base_unit' => 'PAIR',
                'reorder_level' => '50.0000',
                'min_order_qty' => '100.0000',
                'hsn_code' => '83021010',
                'gst_rate' => '18.00',
                'opening_qty' => '300.0000',
                'closing_qty' => '220.0000',
                'closing_rate' => '210.0000',
                'closing_qty_display' => '220 PAIR',
                'closing_value' => '46200.00',
                'standard_cost' => '195.0000',
                'standard_price' => '290.0000',
                'godowns' => ['Main Showroom' => 70, 'Industrial Warehouse' => 150],
            ],
            [
                'tally_guid' => 'ot-demo-si-08',
                'master_id' => 308,
                'name' => 'Heavy Duty Overhead Door Closer 80kg',
                'part_no' => 'OT-DC-HD-80',
                'stock_group_name' => 'Concealed Hinges & Closers',
                'stock_group_guid' => 'ot-demo-sg-hinges',
                'category_name' => 'Door Controls',
                'base_unit' => 'NOS',
                'reorder_level' => '10.0000',
                'min_order_qty' => '15.0000',
                'hsn_code' => '83026000',
                'gst_rate' => '18.00',
                'opening_qty' => '12.0000',
                'closing_qty' => '0.0000',
                'closing_rate' => '1650.0000',
                'closing_qty_display' => '0 NOS',
                'closing_value' => '0.00',
                'standard_cost' => '1580.0000',
                'standard_price' => '2250.0000',
                'godowns' => ['Main Showroom' => 0, 'Industrial Warehouse' => 0],
            ],
        ];

        $rows = [];

        foreach ($items as $item) {
            $rows[] = [
                'tally_company_id' => $companyId,
                'tally_guid' => $item['tally_guid'],
                'master_id' => $item['master_id'],
                'alter_id' => $item['master_id'] + 100,
                'name' => $item['name'],
                'part_no' => $item['part_no'],
                'stock_group_name' => $item['stock_group_name'],
                'stock_group_guid' => $item['stock_group_guid'],
                'category_name' => $item['category_name'],
                'base_unit' => $item['base_unit'],
                'additional_unit' => null,
                'unit_conversion' => null,
                'reorder_level' => $item['reorder_level'],
                'min_order_qty' => $item['min_order_qty'],
                'has_batches' => false,
                'hsn_code' => $item['hsn_code'],
                'gst_rate' => $item['gst_rate'],
                'gst_taxability' => 'Taxable',
                'opening_qty' => $item['opening_qty'],
                'closing_qty' => $item['closing_qty'],
                'closing_rate' => $item['closing_rate'],
                'closing_qty_display' => $item['closing_qty_display'],
                'closing_value' => $item['closing_value'],
                'standard_cost' => $item['standard_cost'],
                'standard_price' => $item['standard_price'],
                'aliases_json' => json_encode([$item['part_no']], JSON_THROW_ON_ERROR),
                'godown_balances_json' => json_encode($item['godowns'], JSON_THROW_ON_ERROR),
                'deleted_in_tally_at' => null,
                'synced_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('tally_stock_items')->upsert(
            $rows,
            ['tally_company_id', 'tally_guid'],
            [
                'master_id',
                'alter_id',
                'name',
                'part_no',
                'stock_group_name',
                'stock_group_guid',
                'category_name',
                'base_unit',
                'reorder_level',
                'min_order_qty',
                'hsn_code',
                'gst_rate',
                'gst_taxability',
                'opening_qty',
                'closing_qty',
                'closing_rate',
                'closing_qty_display',
                'closing_value',
                'standard_cost',
                'standard_price',
                'aliases_json',
                'godown_balances_json',
                'deleted_in_tally_at',
                'synced_at',
                'updated_at',
            ]
        );
    }

    /**
     * Upsert Sandbox ledgers covering Debtors, Creditors, Cash/Bank, Sales, Purchase, Taxes, and Expenses.
     */
    protected function seedLedgers(
        int $companyId,
        string $debtorIntraGstin,
        string $debtorInterGstin,
        string $creditorInterGstin,
        Carbon $now,
    ): void {
        $rows = [
            [
                'tally_company_id' => $companyId,
                'tally_guid' => 'ot-demo-led-debtor-1',
                'master_id' => 401,
                'alter_id' => 401,
                'name' => 'Horizon Builders & Interiors',
                'parent_group' => 'Sundry Debtors',
                'primary_group' => 'sundry_debtors',
                'gstin' => $debtorIntraGstin,
                'gst_reg_type' => 'Regular',
                'pan' => substr($debtorIntraGstin, 2, 10),
                'mobile' => '9829012345',
                'phone' => null,
                'email' => 'accounts@horizonbuilders.example',
                'state_name' => 'Rajasthan',
                'pincode' => '302001',
                'address_text' => 'Plot 42, Tonk Road Industrial Area, Jaipur',
                'is_billwise_on' => true,
                'is_favourite' => true,
                'credit_days' => 30,
                'credit_limit' => '500000.00',
                'opening_balance' => '-65000.00',
                'closing_balance' => '-145000.00',
                'deleted_in_tally_at' => null,
                'synced_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'tally_company_id' => $companyId,
                'tally_guid' => 'ot-demo-led-debtor-2',
                'master_id' => 402,
                'alter_id' => 402,
                'name' => 'Summit Hospitality Projects',
                'parent_group' => 'Sundry Debtors',
                'primary_group' => 'sundry_debtors',
                'gstin' => $debtorInterGstin,
                'gst_reg_type' => 'Regular',
                'pan' => substr($debtorInterGstin, 2, 10),
                'mobile' => '9820067890',
                'phone' => null,
                'email' => 'procurement@summithospitality.example',
                'state_name' => 'Maharashtra',
                'pincode' => '400013',
                'address_text' => 'Lower Parel Commercial Hub, Mumbai',
                'is_billwise_on' => true,
                'is_favourite' => false,
                'credit_days' => 30,
                'credit_limit' => '350000.00',
                'opening_balance' => '0.00',
                'closing_balance' => '-54000.00',
                'deleted_in_tally_at' => null,
                'synced_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'tally_company_id' => $companyId,
                'tally_guid' => 'ot-demo-led-creditor-1',
                'master_id' => 403,
                'alter_id' => 403,
                'name' => 'Kaveri Precision Castings Ltd',
                'parent_group' => 'Sundry Creditors',
                'primary_group' => 'sundry_creditors',
                'gstin' => $creditorInterGstin,
                'gst_reg_type' => 'Regular',
                'pan' => substr($creditorInterGstin, 2, 10),
                'mobile' => '9811054321',
                'phone' => null,
                'email' => 'dispatch@kaveriprecision.example',
                'state_name' => 'Delhi',
                'pincode' => '110020',
                'address_text' => 'Okhla Phase II, New Delhi',
                'is_billwise_on' => true,
                'is_favourite' => false,
                'credit_days' => 45,
                'credit_limit' => null,
                'opening_balance' => '25000.00',
                'closing_balance' => '64900.00',
                'deleted_in_tally_at' => null,
                'synced_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'tally_company_id' => $companyId,
                'tally_guid' => 'ot-demo-led-bank',
                'master_id' => 404,
                'alter_id' => 404,
                'name' => 'HDFC Current Account',
                'parent_group' => 'Bank Accounts',
                'primary_group' => 'cash_bank',
                'gstin' => null,
                'gst_reg_type' => null,
                'pan' => null,
                'mobile' => null,
                'phone' => null,
                'email' => null,
                'state_name' => 'Rajasthan',
                'pincode' => null,
                'address_text' => null,
                'is_billwise_on' => false,
                'is_favourite' => false,
                'credit_days' => null,
                'credit_limit' => null,
                'opening_balance' => '-380000.00',
                'closing_balance' => '-425000.00',
                'deleted_in_tally_at' => null,
                'synced_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'tally_company_id' => $companyId,
                'tally_guid' => 'ot-demo-led-sales',
                'master_id' => 405,
                'alter_id' => 405,
                'name' => 'Architectural Hardware Sales',
                'parent_group' => 'Sales Accounts',
                'primary_group' => 'sales',
                'gstin' => null,
                'gst_reg_type' => null,
                'pan' => null,
                'mobile' => null,
                'phone' => null,
                'email' => null,
                'state_name' => null,
                'pincode' => null,
                'address_text' => null,
                'is_billwise_on' => false,
                'is_favourite' => false,
                'credit_days' => null,
                'credit_limit' => null,
                'opening_balance' => '0.00',
                'closing_balance' => '130762.71',
                'deleted_in_tally_at' => null,
                'synced_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'tally_company_id' => $companyId,
                'tally_guid' => 'ot-demo-led-purchase',
                'master_id' => 406,
                'alter_id' => 406,
                'name' => 'Hardware Purchases',
                'parent_group' => 'Purchase Accounts',
                'primary_group' => 'purchase',
                'gstin' => null,
                'gst_reg_type' => null,
                'pan' => null,
                'mobile' => null,
                'phone' => null,
                'email' => null,
                'state_name' => null,
                'pincode' => null,
                'address_text' => null,
                'is_billwise_on' => false,
                'is_favourite' => false,
                'credit_days' => null,
                'credit_limit' => null,
                'opening_balance' => '0.00',
                'closing_balance' => '-85000.00',
                'deleted_in_tally_at' => null,
                'synced_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'tally_company_id' => $companyId,
                'tally_guid' => 'ot-demo-led-cgst',
                'master_id' => 407,
                'alter_id' => 407,
                'name' => 'Output CGST @ 9%',
                'parent_group' => 'Duties & Taxes',
                'primary_group' => 'duties_taxes',
                'gstin' => null,
                'gst_reg_type' => null,
                'pan' => null,
                'mobile' => null,
                'phone' => null,
                'email' => null,
                'state_name' => null,
                'pincode' => null,
                'address_text' => null,
                'is_billwise_on' => false,
                'is_favourite' => false,
                'credit_days' => null,
                'credit_limit' => null,
                'opening_balance' => '0.00',
                'closing_balance' => '7650.00',
                'deleted_in_tally_at' => null,
                'synced_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'tally_company_id' => $companyId,
                'tally_guid' => 'ot-demo-led-sgst',
                'master_id' => 408,
                'alter_id' => 408,
                'name' => 'Output SGST @ 9%',
                'parent_group' => 'Duties & Taxes',
                'primary_group' => 'duties_taxes',
                'gstin' => null,
                'gst_reg_type' => null,
                'pan' => null,
                'mobile' => null,
                'phone' => null,
                'email' => null,
                'state_name' => null,
                'pincode' => null,
                'address_text' => null,
                'is_billwise_on' => false,
                'is_favourite' => false,
                'credit_days' => null,
                'credit_limit' => null,
                'opening_balance' => '0.00',
                'closing_balance' => '7650.00',
                'deleted_in_tally_at' => null,
                'synced_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'tally_company_id' => $companyId,
                'tally_guid' => 'ot-demo-led-igst',
                'master_id' => 409,
                'alter_id' => 409,
                'name' => 'Output IGST @ 18%',
                'parent_group' => 'Duties & Taxes',
                'primary_group' => 'duties_taxes',
                'gstin' => null,
                'gst_reg_type' => null,
                'pan' => null,
                'mobile' => null,
                'phone' => null,
                'email' => null,
                'state_name' => null,
                'pincode' => null,
                'address_text' => null,
                'is_billwise_on' => false,
                'is_favourite' => false,
                'credit_days' => null,
                'credit_limit' => null,
                'opening_balance' => '0.00',
                'closing_balance' => '8237.29',
                'deleted_in_tally_at' => null,
                'synced_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'tally_company_id' => $companyId,
                'tally_guid' => 'ot-demo-led-expense',
                'master_id' => 410,
                'alter_id' => 410,
                'name' => 'Showroom Freight & Logistics',
                'parent_group' => 'Direct Expenses',
                'primary_group' => 'expenses',
                'gstin' => null,
                'gst_reg_type' => null,
                'pan' => null,
                'mobile' => null,
                'phone' => null,
                'email' => null,
                'state_name' => null,
                'pincode' => null,
                'address_text' => null,
                'is_billwise_on' => false,
                'is_favourite' => false,
                'credit_days' => null,
                'credit_limit' => null,
                'opening_balance' => '0.00',
                'closing_balance' => '-12500.00',
                'deleted_in_tally_at' => null,
                'synced_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ];

        DB::table('tally_ledgers')->upsert(
            $rows,
            ['tally_company_id', 'tally_guid'],
            [
                'master_id',
                'alter_id',
                'name',
                'parent_group',
                'primary_group',
                'gstin',
                'gst_reg_type',
                'pan',
                'mobile',
                'email',
                'state_name',
                'pincode',
                'address_text',
                'is_billwise_on',
                'is_favourite',
                'credit_days',
                'credit_limit',
                'opening_balance',
                'closing_balance',
                'deleted_in_tally_at',
                'synced_at',
                'updated_at',
            ]
        );
    }

    /**
     * Upsert eight balanced Sandbox vouchers (Sales, Purchase, Receipt, Payment, Credit Note) with lines and ledger entries.
     *
     * @param  array{from: string, to: string, fy_label: string}  $fy
     */
    protected function seedVouchers(
        int $companyId,
        Carbon $today,
        array $fy,
        string $debtorIntraGstin,
        string $debtorInterGstin,
        string $creditorInterGstin,
        Carbon $now,
    ): void {
        $fyStart = Carbon::parse($fy['from'])->startOfDay();

        $dateAgo = static fn (int $days): string => $today->copy()->subDays($days)->max($fyStart)->format('Y-m-d');

        $vouchers = [
            [
                'tally_guid' => 'ot-demo-vch-sale-01',
                'master_id' => 1001,
                'alter_id' => 1081,
                'voucher_type' => 'Sales',
                'voucher_type_parent' => 'sales',
                'voucher_number' => 'INV-SBX-001',
                'voucher_date' => $dateAgo(0),
                'party_ledger_guid' => 'ot-demo-led-debtor-1',
                'party_name' => 'Horizon Builders & Interiors',
                'party_gstin' => $debtorIntraGstin,
                'place_of_supply' => 'Rajasthan',
                'taxable_amount' => '50000.00',
                'tax_amount' => '9000.00',
                'total_amount' => '59000.00',
                'narration' => 'Architectural locks and soft-close hinges dispatched from Main Showroom.',
                'is_invoice' => true,
                'lines' => [
                    [
                        'line_index' => 0,
                        'stock_item_guid' => 'ot-demo-si-01',
                        'stock_item_name' => 'SS 304 Mortise Lock Set 60mm',
                        'sku_part_no' => 'OT-ML-304-60',
                        'godown_name' => 'Main Showroom',
                        'unit' => 'SET',
                        'hsn_code' => '830140',
                        'accounting_ledger_name' => 'Architectural Hardware Sales',
                        'actual_qty' => '25.0000',
                        'billed_qty' => '25.0000',
                        'rate' => '1600.0000',
                        'gst_rate' => '18.00',
                        'amount' => '40000.00',
                        'is_debit' => false,
                    ],
                    [
                        'line_index' => 1,
                        'stock_item_guid' => 'ot-demo-si-07',
                        'stock_item_name' => 'Hydraulic Soft-Close Hinge 110 Deg',
                        'sku_part_no' => 'OT-HG-SC-110',
                        'godown_name' => 'Main Showroom',
                        'unit' => 'PAIR',
                        'hsn_code' => '83021010',
                        'accounting_ledger_name' => 'Architectural Hardware Sales',
                        'actual_qty' => '40.0000',
                        'billed_qty' => '40.0000',
                        'rate' => '250.0000',
                        'gst_rate' => '18.00',
                        'amount' => '10000.00',
                        'is_debit' => false,
                    ],
                ],
                'entries' => [
                    ['entry_index' => 0, 'ledger_guid' => 'ot-demo-led-debtor-1', 'ledger_name' => 'Horizon Builders & Interiors', 'is_party_ledger' => true, 'is_debit' => true, 'signed_amount' => '-59000.00'],
                    ['entry_index' => 1, 'ledger_guid' => 'ot-demo-led-sales', 'ledger_name' => 'Architectural Hardware Sales', 'is_party_ledger' => false, 'is_debit' => false, 'signed_amount' => '50000.00'],
                    ['entry_index' => 2, 'ledger_guid' => 'ot-demo-led-cgst', 'ledger_name' => 'Output CGST @ 9%', 'is_party_ledger' => false, 'is_debit' => false, 'signed_amount' => '4500.00'],
                    ['entry_index' => 3, 'ledger_guid' => 'ot-demo-led-sgst', 'ledger_name' => 'Output SGST @ 9%', 'is_party_ledger' => false, 'is_debit' => false, 'signed_amount' => '4500.00'],
                ],
            ],
            [
                'tally_guid' => 'ot-demo-vch-sale-02',
                'master_id' => 1002,
                'alter_id' => 1082,
                'voucher_type' => 'Sales',
                'voucher_type_parent' => 'sales',
                'voucher_number' => 'INV-SBX-002',
                'voucher_date' => $dateAgo(18),
                'party_ledger_guid' => 'ot-demo-led-debtor-1',
                'party_name' => 'Horizon Builders & Interiors',
                'party_gstin' => $debtorIntraGstin,
                'place_of_supply' => 'Rajasthan',
                'taxable_amount' => '40000.00',
                'tax_amount' => '7200.00',
                'total_amount' => '47200.00',
                'narration' => 'PVD Rose Gold entrance pulls and matte black lever sets.',
                'is_invoice' => true,
                'lines' => [
                    [
                        'line_index' => 0,
                        'stock_item_guid' => 'ot-demo-si-04',
                        'stock_item_name' => 'PVD Rose Gold Pull Handle 600mm',
                        'sku_part_no' => 'OT-PH-RG-600',
                        'godown_name' => 'Main Showroom',
                        'unit' => 'PAIR',
                        'hsn_code' => '83024110',
                        'accounting_ledger_name' => 'Architectural Hardware Sales',
                        'actual_qty' => '12.0000',
                        'billed_qty' => '12.0000',
                        'rate' => '2500.0000',
                        'gst_rate' => '18.00',
                        'amount' => '30000.00',
                        'is_debit' => false,
                    ],
                    [
                        'line_index' => 1,
                        'stock_item_guid' => 'ot-demo-si-05',
                        'stock_item_name' => 'Matte Black Lever Handle On Rose',
                        'sku_part_no' => 'OT-LH-MB-01',
                        'godown_name' => 'Main Showroom',
                        'unit' => 'SET',
                        'hsn_code' => '83024110',
                        'accounting_ledger_name' => 'Architectural Hardware Sales',
                        'actual_qty' => '8.0000',
                        'billed_qty' => '8.0000',
                        'rate' => '1250.0000',
                        'gst_rate' => '18.00',
                        'amount' => '10000.00',
                        'is_debit' => false,
                    ],
                ],
                'entries' => [
                    ['entry_index' => 0, 'ledger_guid' => 'ot-demo-led-debtor-1', 'ledger_name' => 'Horizon Builders & Interiors', 'is_party_ledger' => true, 'is_debit' => true, 'signed_amount' => '-47200.00'],
                    ['entry_index' => 1, 'ledger_guid' => 'ot-demo-led-sales', 'ledger_name' => 'Architectural Hardware Sales', 'is_party_ledger' => false, 'is_debit' => false, 'signed_amount' => '40000.00'],
                    ['entry_index' => 2, 'ledger_guid' => 'ot-demo-led-cgst', 'ledger_name' => 'Output CGST @ 9%', 'is_party_ledger' => false, 'is_debit' => false, 'signed_amount' => '3600.00'],
                    ['entry_index' => 3, 'ledger_guid' => 'ot-demo-led-sgst', 'ledger_name' => 'Output SGST @ 9%', 'is_party_ledger' => false, 'is_debit' => false, 'signed_amount' => '3600.00'],
                ],
            ],
            [
                'tally_guid' => 'ot-demo-vch-sale-03',
                'master_id' => 1003,
                'alter_id' => 1083,
                'voucher_type' => 'Sales',
                'voucher_type_parent' => 'sales',
                'voucher_number' => 'INV-SBX-003',
                'voucher_date' => $dateAgo(48),
                'party_ledger_guid' => 'ot-demo-led-debtor-2',
                'party_name' => 'Summit Hospitality Projects',
                'party_gstin' => $debtorInterGstin,
                'place_of_supply' => 'Maharashtra',
                'taxable_amount' => '45762.71',
                'tax_amount' => '8237.29',
                'total_amount' => '54000.00',
                'narration' => 'Inter-state hospitality smart locks and brass cylinders.',
                'is_invoice' => true,
                'lines' => [
                    [
                        'line_index' => 0,
                        'stock_item_guid' => 'ot-demo-si-02',
                        'stock_item_name' => 'Smart Fingerprint Rim Lock',
                        'sku_part_no' => 'OT-SL-BIO-01',
                        'godown_name' => 'Industrial Warehouse',
                        'unit' => 'NOS',
                        'hsn_code' => '830140',
                        'accounting_ledger_name' => 'Architectural Hardware Sales',
                        'actual_qty' => '5.0000',
                        'billed_qty' => '5.0000',
                        'rate' => '8000.0000',
                        'gst_rate' => '18.00',
                        'amount' => '40000.00',
                        'is_debit' => false,
                    ],
                    [
                        'line_index' => 1,
                        'stock_item_guid' => 'ot-demo-si-03',
                        'stock_item_name' => 'Brass Pin Cylinder 70mm Satin',
                        'sku_part_no' => 'OT-CY-BR-70',
                        'godown_name' => 'Main Showroom',
                        'unit' => 'NOS',
                        'hsn_code' => '830160',
                        'accounting_ledger_name' => 'Architectural Hardware Sales',
                        'actual_qty' => '10.0000',
                        'billed_qty' => '10.0000',
                        'rate' => '576.2710',
                        'gst_rate' => '18.00',
                        'amount' => '5762.71',
                        'is_debit' => false,
                    ],
                ],
                'entries' => [
                    ['entry_index' => 0, 'ledger_guid' => 'ot-demo-led-debtor-2', 'ledger_name' => 'Summit Hospitality Projects', 'is_party_ledger' => true, 'is_debit' => true, 'signed_amount' => '-54000.00'],
                    ['entry_index' => 1, 'ledger_guid' => 'ot-demo-led-sales', 'ledger_name' => 'Architectural Hardware Sales', 'is_party_ledger' => false, 'is_debit' => false, 'signed_amount' => '45762.71'],
                    ['entry_index' => 2, 'ledger_guid' => 'ot-demo-led-igst', 'ledger_name' => 'Output IGST @ 18%', 'is_party_ledger' => false, 'is_debit' => false, 'signed_amount' => '8237.29'],
                ],
            ],
            [
                'tally_guid' => 'ot-demo-vch-pur-01',
                'master_id' => 1004,
                'alter_id' => 1084,
                'voucher_type' => 'Purchase',
                'voucher_type_parent' => 'purchase',
                'voucher_number' => 'PUR-SBX-001',
                'voucher_date' => $dateAgo(25),
                'party_ledger_guid' => 'ot-demo-led-creditor-1',
                'party_name' => 'Kaveri Precision Castings Ltd',
                'party_gstin' => $creditorInterGstin,
                'place_of_supply' => 'Delhi',
                'taxable_amount' => '55000.00',
                'tax_amount' => '9900.00',
                'total_amount' => '64900.00',
                'narration' => 'Stock replenishment for SS 304 mortise locks and hydraulic hinges.',
                'is_invoice' => true,
                'lines' => [
                    [
                        'line_index' => 0,
                        'stock_item_guid' => 'ot-demo-si-01',
                        'stock_item_name' => 'SS 304 Mortise Lock Set 60mm',
                        'sku_part_no' => 'OT-ML-304-60',
                        'godown_name' => 'Industrial Warehouse',
                        'unit' => 'SET',
                        'hsn_code' => '830140',
                        'accounting_ledger_name' => 'Hardware Purchases',
                        'actual_qty' => '30.0000',
                        'billed_qty' => '30.0000',
                        'rate' => '1250.0000',
                        'gst_rate' => '18.00',
                        'amount' => '37500.00',
                        'is_debit' => true,
                    ],
                    [
                        'line_index' => 1,
                        'stock_item_guid' => 'ot-demo-si-07',
                        'stock_item_name' => 'Hydraulic Soft-Close Hinge 110 Deg',
                        'sku_part_no' => 'OT-HG-SC-110',
                        'godown_name' => 'Industrial Warehouse',
                        'unit' => 'PAIR',
                        'hsn_code' => '83021010',
                        'accounting_ledger_name' => 'Hardware Purchases',
                        'actual_qty' => '100.0000',
                        'billed_qty' => '100.0000',
                        'rate' => '175.0000',
                        'gst_rate' => '18.00',
                        'amount' => '17500.00',
                        'is_debit' => true,
                    ],
                ],
                'entries' => [
                    ['entry_index' => 0, 'ledger_guid' => 'ot-demo-led-purchase', 'ledger_name' => 'Hardware Purchases', 'is_party_ledger' => false, 'is_debit' => true, 'signed_amount' => '-55000.00'],
                    ['entry_index' => 1, 'ledger_guid' => 'ot-demo-led-igst', 'ledger_name' => 'Output IGST @ 18%', 'is_party_ledger' => false, 'is_debit' => true, 'signed_amount' => '-9900.00'],
                    ['entry_index' => 2, 'ledger_guid' => 'ot-demo-led-creditor-1', 'ledger_name' => 'Kaveri Precision Castings Ltd', 'is_party_ledger' => true, 'is_debit' => false, 'signed_amount' => '64900.00'],
                ],
            ],
            [
                'tally_guid' => 'ot-demo-vch-pur-02',
                'master_id' => 1005,
                'alter_id' => 1085,
                'voucher_type' => 'Purchase',
                'voucher_type_parent' => 'purchase',
                'voucher_number' => 'PUR-SBX-002',
                'voucher_date' => $dateAgo(70),
                'party_ledger_guid' => 'ot-demo-led-creditor-1',
                'party_name' => 'Kaveri Precision Castings Ltd',
                'party_gstin' => $creditorInterGstin,
                'place_of_supply' => 'Delhi',
                'taxable_amount' => '30000.00',
                'tax_amount' => '5400.00',
                'total_amount' => '35400.00',
                'narration' => 'Quarterly PVD Rose Gold pull handle restock.',
                'is_invoice' => true,
                'lines' => [
                    [
                        'line_index' => 0,
                        'stock_item_guid' => 'ot-demo-si-04',
                        'stock_item_name' => 'PVD Rose Gold Pull Handle 600mm',
                        'sku_part_no' => 'OT-PH-RG-600',
                        'godown_name' => 'Industrial Warehouse',
                        'unit' => 'PAIR',
                        'hsn_code' => '83024110',
                        'accounting_ledger_name' => 'Hardware Purchases',
                        'actual_qty' => '16.0000',
                        'billed_qty' => '16.0000',
                        'rate' => '1875.0000',
                        'gst_rate' => '18.00',
                        'amount' => '30000.00',
                        'is_debit' => true,
                    ],
                ],
                'entries' => [
                    ['entry_index' => 0, 'ledger_guid' => 'ot-demo-led-purchase', 'ledger_name' => 'Hardware Purchases', 'is_party_ledger' => false, 'is_debit' => true, 'signed_amount' => '-30000.00'],
                    ['entry_index' => 1, 'ledger_guid' => 'ot-demo-led-igst', 'ledger_name' => 'Output IGST @ 18%', 'is_party_ledger' => false, 'is_debit' => true, 'signed_amount' => '-5400.00'],
                    ['entry_index' => 2, 'ledger_guid' => 'ot-demo-led-creditor-1', 'ledger_name' => 'Kaveri Precision Castings Ltd', 'is_party_ledger' => true, 'is_debit' => false, 'signed_amount' => '35400.00'],
                ],
            ],
            [
                'tally_guid' => 'ot-demo-vch-rcpt-01',
                'master_id' => 1006,
                'alter_id' => 1086,
                'voucher_type' => 'Receipt',
                'voucher_type_parent' => 'receipt',
                'voucher_number' => 'RCPT-SBX-001',
                'voucher_date' => $dateAgo(10),
                'party_ledger_guid' => 'ot-demo-led-debtor-1',
                'party_name' => 'Horizon Builders & Interiors',
                'party_gstin' => $debtorIntraGstin,
                'place_of_supply' => 'Rajasthan',
                'taxable_amount' => '35000.00',
                'tax_amount' => '0.00',
                'total_amount' => '35000.00',
                'narration' => 'NEFT receipt against running account.',
                'is_invoice' => false,
                'lines' => [],
                'entries' => [
                    ['entry_index' => 0, 'ledger_guid' => 'ot-demo-led-bank', 'ledger_name' => 'HDFC Current Account', 'is_party_ledger' => false, 'is_debit' => true, 'signed_amount' => '-35000.00'],
                    ['entry_index' => 1, 'ledger_guid' => 'ot-demo-led-debtor-1', 'ledger_name' => 'Horizon Builders & Interiors', 'is_party_ledger' => true, 'is_debit' => false, 'signed_amount' => '35000.00'],
                ],
            ],
            [
                'tally_guid' => 'ot-demo-vch-pay-01',
                'master_id' => 1007,
                'alter_id' => 1087,
                'voucher_type' => 'Payment',
                'voucher_type_parent' => 'payment',
                'voucher_number' => 'PAY-SBX-001',
                'voucher_date' => $dateAgo(12),
                'party_ledger_guid' => 'ot-demo-led-expense',
                'party_name' => 'Showroom Freight & Logistics',
                'party_gstin' => null,
                'place_of_supply' => 'Rajasthan',
                'taxable_amount' => '12500.00',
                'tax_amount' => '0.00',
                'total_amount' => '12500.00',
                'narration' => 'Monthly inbound and outbound hardware freight settlement.',
                'is_invoice' => false,
                'lines' => [],
                'entries' => [
                    ['entry_index' => 0, 'ledger_guid' => 'ot-demo-led-expense', 'ledger_name' => 'Showroom Freight & Logistics', 'is_party_ledger' => false, 'is_debit' => true, 'signed_amount' => '-12500.00'],
                    ['entry_index' => 1, 'ledger_guid' => 'ot-demo-led-bank', 'ledger_name' => 'HDFC Current Account', 'is_party_ledger' => false, 'is_debit' => false, 'signed_amount' => '12500.00'],
                ],
            ],
            [
                'tally_guid' => 'ot-demo-vch-cn-01',
                'master_id' => 1008,
                'alter_id' => 1088,
                'voucher_type' => 'Credit Note',
                'voucher_type_parent' => 'credit_note',
                'voucher_number' => 'CN-SBX-001',
                'voucher_date' => $dateAgo(6),
                'party_ledger_guid' => 'ot-demo-led-debtor-1',
                'party_name' => 'Horizon Builders & Interiors',
                'party_gstin' => $debtorIntraGstin,
                'place_of_supply' => 'Rajasthan',
                'taxable_amount' => '5000.00',
                'tax_amount' => '900.00',
                'total_amount' => '5900.00',
                'narration' => 'Return of 4 unused matte black lever handle sets.',
                'is_invoice' => true,
                'lines' => [
                    [
                        'line_index' => 0,
                        'stock_item_guid' => 'ot-demo-si-05',
                        'stock_item_name' => 'Matte Black Lever Handle On Rose',
                        'sku_part_no' => 'OT-LH-MB-01',
                        'godown_name' => 'Main Showroom',
                        'unit' => 'SET',
                        'hsn_code' => '83024110',
                        'accounting_ledger_name' => 'Architectural Hardware Sales',
                        'actual_qty' => '4.0000',
                        'billed_qty' => '4.0000',
                        'rate' => '1250.0000',
                        'gst_rate' => '18.00',
                        'amount' => '5000.00',
                        'is_debit' => true,
                    ],
                ],
                'entries' => [
                    ['entry_index' => 0, 'ledger_guid' => 'ot-demo-led-sales', 'ledger_name' => 'Architectural Hardware Sales', 'is_party_ledger' => false, 'is_debit' => true, 'signed_amount' => '-5000.00'],
                    ['entry_index' => 1, 'ledger_guid' => 'ot-demo-led-cgst', 'ledger_name' => 'Output CGST @ 9%', 'is_party_ledger' => false, 'is_debit' => true, 'signed_amount' => '-450.00'],
                    ['entry_index' => 2, 'ledger_guid' => 'ot-demo-led-sgst', 'ledger_name' => 'Output SGST @ 9%', 'is_party_ledger' => false, 'is_debit' => true, 'signed_amount' => '-450.00'],
                    ['entry_index' => 3, 'ledger_guid' => 'ot-demo-led-debtor-1', 'ledger_name' => 'Horizon Builders & Interiors', 'is_party_ledger' => true, 'is_debit' => false, 'signed_amount' => '5900.00'],
                ],
            ],
        ];

        $voucherRows = [];

        foreach ($vouchers as $voucher) {
            $voucherRows[] = [
                'tally_company_id' => $companyId,
                'tally_guid' => $voucher['tally_guid'],
                'master_id' => $voucher['master_id'],
                'alter_id' => $voucher['alter_id'],
                'remote_id' => null,
                'voucher_type' => $voucher['voucher_type'],
                'voucher_type_parent' => $voucher['voucher_type_parent'],
                'voucher_number' => $voucher['voucher_number'],
                'voucher_date' => $voucher['voucher_date'],
                'effective_date' => $voucher['voucher_date'],
                'reference_date' => null,
                'reference_no' => null,
                'party_ledger_guid' => $voucher['party_ledger_guid'],
                'party_name' => $voucher['party_name'],
                'party_gstin' => $voucher['party_gstin'],
                'place_of_supply' => $voucher['place_of_supply'],
                'cost_centre_name' => null,
                'total_amount' => $voucher['total_amount'],
                'taxable_amount' => $voucher['taxable_amount'],
                'tax_amount' => $voucher['tax_amount'],
                'narration' => $voucher['narration'],
                'is_invoice' => $voucher['is_invoice'],
                'is_cancelled' => false,
                'is_optional' => false,
                'is_post_dated' => false,
                'deleted_in_tally_at' => null,
                'synced_at' => $now,
                'payload_hash' => hash('sha256', $voucher['tally_guid'].'|'.$voucher['total_amount']),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('tally_vouchers')->upsert(
            $voucherRows,
            ['tally_company_id', 'tally_guid'],
            [
                'master_id',
                'alter_id',
                'voucher_type',
                'voucher_type_parent',
                'voucher_number',
                'voucher_date',
                'effective_date',
                'party_ledger_guid',
                'party_name',
                'party_gstin',
                'place_of_supply',
                'total_amount',
                'taxable_amount',
                'tax_amount',
                'narration',
                'is_invoice',
                'is_cancelled',
                'is_optional',
                'deleted_in_tally_at',
                'synced_at',
                'payload_hash',
                'updated_at',
            ]
        );

        $voucherIdsByGuid = DB::table('tally_vouchers')
            ->where('tally_company_id', $companyId)
            ->whereIn('tally_guid', array_column($vouchers, 'tally_guid'))
            ->pluck('id', 'tally_guid');

        $lineRows = [];

        $entryRows = [];

        foreach ($vouchers as $voucher) {
            $voucherId = (int) $voucherIdsByGuid[$voucher['tally_guid']];

            foreach ($voucher['lines'] as $line) {
                $lineRows[] = [
                    'tally_company_id' => $companyId,
                    'tally_voucher_id' => $voucherId,
                    'line_index' => $line['line_index'],
                    'stock_item_guid' => $line['stock_item_guid'],
                    'stock_item_name' => $line['stock_item_name'],
                    'sku_part_no' => $line['sku_part_no'],
                    'godown_name' => $line['godown_name'],
                    'batch_name' => null,
                    'unit' => $line['unit'],
                    'hsn_code' => $line['hsn_code'],
                    'accounting_ledger_name' => $line['accounting_ledger_name'],
                    'actual_qty' => $line['actual_qty'],
                    'billed_qty' => $line['billed_qty'],
                    'rate' => $line['rate'],
                    'discount_pct' => '0.00',
                    'gst_rate' => $line['gst_rate'],
                    'amount' => $line['amount'],
                    'is_debit' => $line['is_debit'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach ($voucher['entries'] as $entry) {
                $entryRows[] = [
                    'tally_company_id' => $companyId,
                    'tally_voucher_id' => $voucherId,
                    'entry_index' => $entry['entry_index'],
                    'ledger_guid' => $entry['ledger_guid'],
                    'ledger_name' => $entry['ledger_name'],
                    'is_party_ledger' => $entry['is_party_ledger'],
                    'is_debit' => $entry['is_debit'],
                    'signed_amount' => $entry['signed_amount'],
                    'bill_allocations_json' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        if ($lineRows !== []) {
            DB::table('tally_voucher_lines')->upsert(
                $lineRows,
                ['tally_voucher_id', 'line_index'],
                [
                    'stock_item_guid',
                    'stock_item_name',
                    'sku_part_no',
                    'godown_name',
                    'unit',
                    'hsn_code',
                    'accounting_ledger_name',
                    'actual_qty',
                    'billed_qty',
                    'rate',
                    'gst_rate',
                    'amount',
                    'is_debit',
                    'updated_at',
                ]
            );
        }

        if ($entryRows !== []) {
            DB::table('tally_voucher_ledger_entries')->upsert(
                $entryRows,
                ['tally_voucher_id', 'entry_index'],
                [
                    'ledger_guid',
                    'ledger_name',
                    'is_party_ledger',
                    'is_debit',
                    'signed_amount',
                    'updated_at',
                ]
            );
        }
    }

    /**
     * Upsert pending bills spanning Not Due, 0-30, 31-60, 61-90, 91-120, and 120+d with On Account residuals.
     */
    protected function seedOutstandingBills(int $companyId, Carbon $today, Carbon $now): void
    {
        $batchId = 'ot-demo-bills-batch-001';

        $rows = [
            [
                'tally_company_id' => $companyId,
                'bill_key_hash' => hash('sha256', 'ot-demo-bill-not-due'),
                'ledger_guid' => 'ot-demo-led-debtor-1',
                'party_name' => 'Horizon Builders & Interiors',
                'party_group' => 'Sundry Debtors',
                'bill_name' => 'INV-SBX-001',
                'bill_date' => $today->copy()->subDays(5)->format('Y-m-d'),
                'due_date' => $today->copy()->addDays(15)->format('Y-m-d'),
                'credit_days' => 20,
                'bill_type' => 'receivable',
                'opening_amount' => '-30000.00',
                'pending_amount' => '-30000.00',
                'is_debit' => true,
                'is_advance' => false,
                'snapshot_batch_id' => $batchId,
                'synced_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'tally_company_id' => $companyId,
                'bill_key_hash' => hash('sha256', 'ot-demo-bill-0-30'),
                'ledger_guid' => 'ot-demo-led-debtor-1',
                'party_name' => 'Horizon Builders & Interiors',
                'party_group' => 'Sundry Debtors',
                'bill_name' => 'INV-SBX-002',
                'bill_date' => $today->copy()->subDays(42)->format('Y-m-d'),
                'due_date' => $today->copy()->subDays(12)->format('Y-m-d'),
                'credit_days' => 30,
                'bill_type' => 'receivable',
                'opening_amount' => '-25000.00',
                'pending_amount' => '-25000.00',
                'is_debit' => true,
                'is_advance' => false,
                'snapshot_batch_id' => $batchId,
                'synced_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'tally_company_id' => $companyId,
                'bill_key_hash' => hash('sha256', 'ot-demo-bill-31-60'),
                'ledger_guid' => 'ot-demo-led-debtor-1',
                'party_name' => 'Horizon Builders & Interiors',
                'party_group' => 'Sundry Debtors',
                'bill_name' => 'INV-SBX-OLD-01',
                'bill_date' => $today->copy()->subDays(75)->format('Y-m-d'),
                'due_date' => $today->copy()->subDays(45)->format('Y-m-d'),
                'credit_days' => 30,
                'bill_type' => 'receivable',
                'opening_amount' => '-20000.00',
                'pending_amount' => '-20000.00',
                'is_debit' => true,
                'is_advance' => false,
                'snapshot_batch_id' => $batchId,
                'synced_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'tally_company_id' => $companyId,
                'bill_key_hash' => hash('sha256', 'ot-demo-bill-61-90'),
                'ledger_guid' => 'ot-demo-led-debtor-1',
                'party_name' => 'Horizon Builders & Interiors',
                'party_group' => 'Sundry Debtors',
                'bill_name' => 'INV-SBX-OLD-02',
                'bill_date' => $today->copy()->subDays(105)->format('Y-m-d'),
                'due_date' => $today->copy()->subDays(75)->format('Y-m-d'),
                'credit_days' => 30,
                'bill_type' => 'receivable',
                'opening_amount' => '-15000.00',
                'pending_amount' => '-15000.00',
                'is_debit' => true,
                'is_advance' => false,
                'snapshot_batch_id' => $batchId,
                'synced_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'tally_company_id' => $companyId,
                'bill_key_hash' => hash('sha256', 'ot-demo-bill-91-120'),
                'ledger_guid' => 'ot-demo-led-debtor-1',
                'party_name' => 'Horizon Builders & Interiors',
                'party_group' => 'Sundry Debtors',
                'bill_name' => 'INV-SBX-OLD-03',
                'bill_date' => $today->copy()->subDays(135)->format('Y-m-d'),
                'due_date' => $today->copy()->subDays(105)->format('Y-m-d'),
                'credit_days' => 30,
                'bill_type' => 'receivable',
                'opening_amount' => '-18000.00',
                'pending_amount' => '-18000.00',
                'is_debit' => true,
                'is_advance' => false,
                'snapshot_batch_id' => $batchId,
                'synced_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'tally_company_id' => $companyId,
                'bill_key_hash' => hash('sha256', 'ot-demo-bill-120-plus'),
                'ledger_guid' => 'ot-demo-led-debtor-1',
                'party_name' => 'Horizon Builders & Interiors',
                'party_group' => 'Sundry Debtors',
                'bill_name' => 'INV-SBX-OLD-04',
                'bill_date' => $today->copy()->subDays(175)->format('Y-m-d'),
                'due_date' => $today->copy()->subDays(145)->format('Y-m-d'),
                'credit_days' => 30,
                'bill_type' => 'receivable',
                'opening_amount' => '-24000.00',
                'pending_amount' => '-24000.00',
                'is_debit' => true,
                'is_advance' => false,
                'snapshot_batch_id' => $batchId,
                'synced_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'tally_company_id' => $companyId,
                'bill_key_hash' => hash('sha256', 'ot-demo-bill-payable-01'),
                'ledger_guid' => 'ot-demo-led-creditor-1',
                'party_name' => 'Kaveri Precision Castings Ltd',
                'party_group' => 'Sundry Creditors',
                'bill_name' => 'PUR-SBX-001',
                'bill_date' => $today->copy()->subDays(25)->format('Y-m-d'),
                'due_date' => $today->copy()->addDays(20)->format('Y-m-d'),
                'credit_days' => 45,
                'bill_type' => 'payable',
                'opening_amount' => '55000.00',
                'pending_amount' => '55000.00',
                'is_debit' => false,
                'is_advance' => false,
                'snapshot_batch_id' => $batchId,
                'synced_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ];

        DB::table('tally_outstanding_bills')->upsert(
            $rows,
            ['tally_company_id', 'bill_key_hash'],
            [
                'ledger_guid',
                'party_name',
                'party_group',
                'bill_name',
                'bill_date',
                'due_date',
                'credit_days',
                'bill_type',
                'opening_amount',
                'pending_amount',
                'is_debit',
                'is_advance',
                'snapshot_batch_id',
                'synced_at',
                'updated_at',
            ]
        );
    }

    /**
     * Upsert balanced Profit & Loss, Balance Sheet, Trial Balance, and Stock Summary snapshots.
     *
     * @param  array{from: string, to: string, fy_label: string}  $fy
     */
    protected function seedReportSnapshots(int $companyId, array $fy, Carbon $now): void
    {
        $snapshots = [
            'profit_and_loss' => [
                'period' => $fy['fy_label'],
                'currency' => 'INR',
                'sales_accounts_paise' => 13076271,
                'closing_stock_paise' => 28229000,
                'opening_stock_paise' => 25000000,
                'purchase_accounts_paise' => 8500000,
                'direct_expenses_paise' => 1250000,
                'gross_profit_paise' => 6555271,
                'indirect_expenses_paise' => 1850000,
                'net_profit_paise' => 4705271,
                'difference_paise' => 0,
            ],
            'balance_sheet' => [
                'as_of' => $fy['to'],
                'currency' => 'INR',
                'liabilities' => [
                    'capital_account_paise' => 78000000,
                    'current_liabilities_paise' => 8843729,
                    'profit_and_loss_paise' => 4705271,
                    'total_liabilities_paise' => 91549000,
                ],
                'assets' => [
                    'fixed_assets_paise' => 920000,
                    'closing_stock_paise' => 28229000,
                    'sundry_debtors_paise' => 19900000,
                    'cash_and_bank_paise' => 42500000,
                    'total_assets_paise' => 91549000,
                ],
                'difference_paise' => 0,
            ],
            'trial_balance' => [
                'period' => $fy['fy_label'],
                'currency' => 'INR',
                'total_debit_paise' => 101850000,
                'total_credit_paise' => 101850000,
                'difference_paise' => 0,
                'groups' => [
                    ['name' => 'Current Assets', 'debit_paise' => 62400000, 'credit_paise' => 0],
                    ['name' => 'Purchase Accounts', 'debit_paise' => 8500000, 'credit_paise' => 0],
                    ['name' => 'Direct Expenses', 'debit_paise' => 1250000, 'credit_paise' => 0],
                    ['name' => 'Sales Accounts', 'debit_paise' => 0, 'credit_paise' => 13076271],
                    ['name' => 'Current Liabilities', 'debit_paise' => 0, 'credit_paise' => 8843729],
                    ['name' => 'Capital Account', 'debit_paise' => 0, 'credit_paise' => 79930000],
                ],
            ],
            'stock_summary' => [
                'as_of' => $fy['to'],
                'currency' => 'INR',
                'total_items' => 8,
                'negative_stock_items' => 1,
                'low_stock_items' => 4,
                'total_closing_value_paise' => 28229000,
                'groups' => [
                    ['name' => 'Architectural Locks', 'qty' => '87.0000', 'value_paise' => 14273000],
                    ['name' => 'Door Handles & Pulls', 'qty' => '182.0000', 'value_paise' => 9336000],
                    ['name' => 'Concealed Hinges & Closers', 'qty' => '220.0000', 'value_paise' => 4620000],
                ],
            ],
        ];

        $rows = [];

        foreach ($snapshots as $reportType => $payload) {
            $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

            $rows[] = [
                'tally_company_id' => $companyId,
                'report_key_hash' => hash('sha256', "{$reportType}|{$fy['from']}|{$fy['to']}"),
                'report_type' => $reportType,
                'period_from' => $fy['from'],
                'period_to' => $fy['to'],
                'alt_mst_id' => 420,
                'alt_vch_id' => 1088,
                'payload_json' => $encoded,
                'is_balanced' => true,
                'checksum_sha256' => hash('sha256', $encoded),
                'fetched_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('tally_report_snapshots')->upsert(
            $rows,
            ['tally_company_id', 'report_key_hash'],
            [
                'report_type',
                'period_from',
                'period_to',
                'alt_mst_id',
                'alt_vch_id',
                'payload_json',
                'is_balanced',
                'checksum_sha256',
                'fetched_at',
                'updated_at',
            ]
        );
    }

    /**
     * Upsert two non-accounting Sandbox quotations ready for one-click conversion.
     */
    protected function seedQuotations(
        int $companyId,
        Carbon $today,
        string $debtorIntraGstin,
        string $debtorInterGstin,
        Carbon $now,
    ): void {
        $firstAdminId = DB::table('admins')->orderBy('id')->value('id');

        $rows = [
            [
                'tally_company_id' => $companyId,
                'quote_number' => 'QT-SBX-0001',
                'quote_date' => $today->copy()->subDays(3)->format('Y-m-d'),
                'valid_until' => $today->copy()->addDays(12)->format('Y-m-d'),
                'party_ledger_guid' => 'ot-demo-led-debtor-1',
                'party_name' => 'Horizon Builders & Interiors',
                'party_mobile' => '9829012345',
                'party_gstin' => $debtorIntraGstin,
                'status' => 'sent',
                'taxable_amount' => '32500.00',
                'tax_amount' => '5850.00',
                'total_amount' => '38350.00',
                'items_json' => json_encode([
                    [
                        'stock_item_guid' => 'ot-demo-si-01',
                        'stock_item_name' => 'SS 304 Mortise Lock Set 60mm',
                        'hsn_code' => '830140',
                        'unit' => 'SET',
                        'qty' => 20,
                        'rate_paise' => 162500,
                        'discount_pct' => 0,
                        'gst_rate' => 18,
                        'taxable_paise' => 3250000,
                        'tax_paise' => 585000,
                        'line_total_paise' => 3835000,
                    ],
                ], JSON_THROW_ON_ERROR),
                'terms_text' => 'Prices ex-showroom. Delivery within 5 working days from confirmation.',
                'converted_outbox_job_id' => null,
                'shared_at' => $now->copy()->subDays(2),
                'created_by_admin_id' => $firstAdminId !== null ? (int) $firstAdminId : null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'tally_company_id' => $companyId,
                'quote_number' => 'QT-SBX-0002',
                'quote_date' => $today->format('Y-m-d'),
                'valid_until' => $today->copy()->addDays(15)->format('Y-m-d'),
                'party_ledger_guid' => 'ot-demo-led-debtor-2',
                'party_name' => 'Summit Hospitality Projects',
                'party_mobile' => '9820067890',
                'party_gstin' => $debtorInterGstin,
                'status' => 'draft',
                'taxable_amount' => '64000.00',
                'tax_amount' => '11520.00',
                'total_amount' => '75520.00',
                'items_json' => json_encode([
                    [
                        'stock_item_guid' => 'ot-demo-si-02',
                        'stock_item_name' => 'Smart Fingerprint Rim Lock',
                        'hsn_code' => '830140',
                        'unit' => 'NOS',
                        'qty' => 8,
                        'rate_paise' => 800000,
                        'discount_pct' => 0,
                        'gst_rate' => 18,
                        'taxable_paise' => 6400000,
                        'tax_paise' => 1152000,
                        'line_total_paise' => 7552000,
                    ],
                ], JSON_THROW_ON_ERROR),
                'terms_text' => 'IGST @ 18% extra. 50% advance with purchase order.',
                'converted_outbox_job_id' => null,
                'shared_at' => null,
                'created_by_admin_id' => $firstAdminId !== null ? (int) $firstAdminId : null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ];

        DB::table('tally_quotations')->upsert(
            $rows,
            ['tally_company_id', 'quote_number'],
            [
                'quote_date',
                'valid_until',
                'party_ledger_guid',
                'party_name',
                'party_mobile',
                'party_gstin',
                'status',
                'taxable_amount',
                'tax_amount',
                'total_amount',
                'items_json',
                'terms_text',
                'shared_at',
                'updated_at',
            ]
        );
    }

    /**
     * Idempotently create or update the Sandbox auto-reminder rule.
     */
    protected function seedReminderRule(int $companyId, Carbon $now): void
    {
        $firstAdminId = DB::table('admins')->orderBy('id')->value('id');

        $existingId = DB::table('tally_reminder_rules')
            ->where('tally_company_id', $companyId)
            ->where('name', self::DEMO_REMINDER_RULE_NAME)
            ->value('id');

        $attributes = [
            'tally_company_id' => $companyId,
            'name' => self::DEMO_REMINDER_RULE_NAME,
            'scope_type' => 'all_debtors',
            'scope_value' => null,
            'channel' => 'whatsapp_wa_me',
            'cadence' => 'after_due',
            'offset_days' => 7,
            'send_time_ist' => '10:30',
            'min_overdue_amount' => '5000.00',
            'template_locale' => 'hi_Latn',
            'auto_stop_on_paid' => true,
            'is_enabled' => true,
            'created_by_admin_id' => $firstAdminId !== null ? (int) $firstAdminId : null,
            'updated_at' => $now,
        ];

        if ($existingId !== null) {
            DB::table('tally_reminder_rules')
                ->where('id', (int) $existingId)
                ->update($attributes);

            return;
        }

        $attributes['created_at'] = $now;

        DB::table('tally_reminder_rules')->insert($attributes);
    }

    /**
     * Upsert the verified Sandbox cloud backup snapshot backed by a local private .otbak artifact.
     */
    protected function seedBackupSnapshot(
        int $companyId,
        int $agentId,
        string $storagePath,
        string $backupBlob,
        Carbon $now,
    ): void {
        $firstAdminId = DB::table('admins')->orderBy('id')->value('id');

        DB::table('tally_backup_snapshots')->upsert(
            [
                [
                    'tally_company_id' => $companyId,
                    'tally_agent_id' => $agentId,
                    'backup_uuid' => self::DEMO_BACKUP_UUID,
                    'status' => 'verified',
                    'snapshot_method' => 'vss',
                    'retention_tier' => 'pinned',
                    'is_pinned' => true,
                    'pin_label' => 'Sandbox Demo Baseline',
                    'storage_disk' => self::DEMO_BACKUP_DISK,
                    'storage_path' => $storagePath,
                    'upload_mode' => 'relay',
                    'multipart_upload_id' => null,
                    'chunk_size_bytes' => 8388608,
                    'total_chunks' => 1,
                    'uploaded_chunks_json' => json_encode([0], JSON_THROW_ON_ERROR),
                    'uncompressed_bytes' => 1048576,
                    'encrypted_bytes' => strlen($backupBlob),
                    'file_count' => 14,
                    'alt_mst_id' => 420,
                    'alt_vch_id' => 1088,
                    'tally_version' => 'TallyPrime 4.1',
                    'company_folder_number' => self::DEMO_COMPANY_NUMBER,
                    'encryption_alg' => 'aes-256-gcm-chunked',
                    'kdf_alg' => 'argon2id',
                    'key_fingerprint' => 'a1b2c3d4e5f60708',
                    'ciphertext_sha256' => hash('sha256', $backupBlob),
                    'manifest_json' => json_encode([
                        'company_number' => self::DEMO_COMPANY_NUMBER,
                        'sandbox' => true,
                        'files' => ['Company.900', 'TranMgr.900', 'Manager.900'],
                    ], JSON_THROW_ON_ERROR),
                    'verified_at' => $now,
                    'last_integrity_check_at' => $now,
                    'created_by_admin_id' => $firstAdminId !== null ? (int) $firstAdminId : null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            ],
            ['backup_uuid'],
            [
                'tally_company_id',
                'tally_agent_id',
                'status',
                'snapshot_method',
                'retention_tier',
                'is_pinned',
                'pin_label',
                'storage_disk',
                'storage_path',
                'encrypted_bytes',
                'ciphertext_sha256',
                'manifest_json',
                'verified_at',
                'last_integrity_check_at',
                'updated_at',
            ]
        );
    }

    /**
     * Grant idempotent owner access on the Sandbox company to every existing Bagisto admin.
     */
    protected function seedAdminAccess(
        TallyCompanyUserAccessRepository $accessRepository,
        int $companyId,
    ): int {
        $adminIds = DB::table('admins')
            ->orderBy('id')
            ->pluck('id');

        foreach ($adminIds as $adminId) {
            $accessRepository->seedOwnerAccess($companyId, (int) $adminId);
        }

        return $adminIds->count();
    }

    /**
     * Append the valid Mod-36 checksum digit to a 14-character Indian GSTIN prefix.
     */
    protected function buildValidGstin(string $prefix14): string
    {
        return $prefix14.(string) GstValidator::computeChecksum($prefix14);
    }

    /**
     * Return the deterministic synthetic encrypted archive payload for the Sandbox backup snapshot.
     */
    protected function demoBackupPayload(): string
    {
        return 'OTBK1'.hash('sha256', self::DEMO_COMPANY_GUID.'|'.self::DEMO_BACKUP_UUID, true).'SANDBOX-DEMO-ARCHIVE';
    }

    /**
     * Return the deterministic storage path for the Sandbox backup artifact.
     */
    protected function demoBackupStoragePath(): string
    {
        $prefix = trim((string) config('tally-sync.backup_prefix', 'tally-backups'), '/');

        return "{$prefix}/sandbox-demo/".self::DEMO_BACKUP_UUID.'.otbak';
    }
}
