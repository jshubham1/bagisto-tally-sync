<?php

return [
    'queue' => env('TALLY_SYNC_QUEUE', 'default'),

    'backup_disk' => env('TALLY_SYNC_BACKUP_DISK', 'private'),

    'backup_prefix' => env('TALLY_SYNC_BACKUP_PREFIX', 'tally-backups'),

    'agent_download_url' => env('TALLY_SYNC_AGENT_DOWNLOAD_URL', 'https://github.com/opentally/opentally-bridge/releases/latest'),

    'rate_limits' => [
        'pair_per_minute' => (int) env('TALLY_SYNC_PAIR_RATE_LIMIT', 5),
        'agent_per_minute' => (int) env('TALLY_SYNC_AGENT_RATE_LIMIT', 120),
        'backup_chunk_per_minute' => (int) env('TALLY_SYNC_BACKUP_CHUNK_RATE_LIMIT', 240),
    ],

    'pairing' => [
        'ttl_minutes' => 10,
        'ip_max_failures' => 5,
        'ip_ban_minutes' => 15,
        'global_max_failures' => 10,
        'global_window_minutes' => 15,
    ],

    'security' => [
        'clock_skew_seconds' => 300,
        'nonce_ttl_seconds' => 600,
        'token_rotation_grace_minutes' => 5,
        'max_wire_bytes' => 2097152,
        'max_inflated_bytes' => 16777216,
        'max_backup_chunk_bytes' => 10485760,
        'default_backup_chunk_bytes' => 8388608,
        'max_batch_rows' => 500,
        'company_lock_seconds' => 45,
        'backup_lock_seconds' => 30,
        'heartbeat_interval_seconds' => 30,
        'heartbeat_offline_minutes' => 10,
    ],

    'default_write_policy' => [
        'default_posting_mode' => 'optional',
        'allow_cancel_external_vouchers' => false,
        'require_two_step_approval_above_paise' => 0,
        'round_off_limit_paise' => 100,
        'voucher_modes' => [
            'sales' => 'optional',
            'quotation' => 'optional',
            'sales_order' => 'optional',
            'delivery_note' => 'optional',
            'credit_note' => 'optional',
            'receipt' => 'optional',
            'purchase' => 'optional',
            'purchase_order' => 'optional',
            'receipt_note' => 'optional',
            'debit_note' => 'optional',
            'payment' => 'optional',
            'contra' => 'optional',
            'journal' => 'optional',
            'stock_journal' => 'optional',
        ],
    ],

    'default_backup_policy' => [
        'enabled' => true,
        'schedule' => 'daily',
        'cadence' => 'daily',
        'time_ist' => '02:00',
        'keep_daily' => 7,
        'keep_weekly' => 4,
        'keep_monthly' => 12,
        'max_folder_bytes' => 4294967296,
        'max_file_count' => 500,
    ],

    'allowed_report_types' => [
        'profit_and_loss',
        'balance_sheet',
        'trial_balance',
        'stock_summary',
        'godown_summary',
        'batch_summary',
        'reorder_status',
        'pending_sales_orders',
        'pending_purchase_orders',
        'cost_centre_summary',
        'cash_flow',
        'bills_receivable',
        'bills_payable',
    ],
];
