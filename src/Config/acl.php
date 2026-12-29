<?php

return [
    [
        'key' => 'tally_sync',
        'name' => 'tally_sync::app.acl.tally-sync',
        'route' => 'admin.tally_sync.dashboard.index',
        'sort' => 7,
    ],
    [
        'key' => 'tally_sync.dashboard',
        'name' => 'tally_sync::app.acl.dashboard',
        'route' => [
            'admin.tally_sync.dashboard.index',
            'admin.tally_sync.dashboard.stats',
        ],
        'sort' => 1,
    ],
    [
        'key' => 'tally_sync.preferences',
        'name' => 'tally_sync::app.acl.preferences',
        'route' => [
            'admin.tally_sync.preferences.locale',
            'admin.tally_sync.preferences.company',
        ],
        'sort' => 2,
    ],
    [
        'key' => 'tally_sync.setup',
        'name' => 'tally_sync::app.acl.setup',
        'route' => [
            'admin.tally_sync.setup.index',
            'admin.tally_sync.setup.status',
            'admin.tally_sync.setup.pair_code',
            'admin.tally_sync.setup.force_sync',
            'admin.tally_sync.setup.sync_runs',
            'admin.tally_sync.setup.policy',
        ],
        'sort' => 3,
    ],
    [
        'key' => 'tally_sync.vouchers',
        'name' => 'tally_sync::app.acl.vouchers',
        'route' => [
            'admin.tally_sync.vouchers.index',
            'admin.tally_sync.vouchers.view',
            'admin.tally_sync.vouchers.pdf',
            'admin.tally_sync.vouchers.thermal',
            'admin.tally_sync.vouchers.eway_json',
            'admin.tally_sync.vouchers.share',
        ],
        'sort' => 4,
    ],
    [
        'key' => 'tally_sync.vouchers.create',
        'name' => 'tally_sync::app.acl.vouchers-create',
        'route' => [
            'admin.tally_sync.vouchers.create',
            'admin.tally_sync.vouchers.store',
            'admin.tally_sync.vouchers.preview',
        ],
        'sort' => 1,
    ],
    [
        'key' => 'tally_sync.vouchers.approve',
        'name' => 'tally_sync::app.acl.vouchers-approve',
        'route' => [
            'admin.tally_sync.approvals.index',
            'admin.tally_sync.approvals.approve',
            'admin.tally_sync.approvals.reject',
            'admin.tally_sync.approvals.retry',
        ],
        'sort' => 2,
    ],
    [
        'key' => 'tally_sync.vouchers.cancel',
        'name' => 'tally_sync::app.acl.vouchers-cancel',
        'route' => [
            'admin.tally_sync.vouchers.cancel',
        ],
        'sort' => 3,
    ],
    [
        'key' => 'tally_sync.quotations',
        'name' => 'tally_sync::app.acl.quotations',
        'route' => [
            'admin.tally_sync.quotations.index',
            'admin.tally_sync.quotations.store',
            'admin.tally_sync.quotations.view',
            'admin.tally_sync.quotations.update',
            'admin.tally_sync.quotations.pdf',
            'admin.tally_sync.quotations.share',
            'admin.tally_sync.quotations.convert',
            'admin.tally_sync.quotations.cancel',
        ],
        'sort' => 5,
    ],
    [
        'key' => 'tally_sync.reports',
        'name' => 'tally_sync::app.acl.reports',
        'route' => [
            'admin.tally_sync.reports.index',
            'admin.tally_sync.reports.show',
            'admin.tally_sync.reports.export',
            'admin.tally_sync.reports.refresh',
        ],
        'sort' => 6,
    ],
    [
        'key' => 'tally_sync.stock',
        'name' => 'tally_sync::app.acl.stock',
        'route' => [
            'admin.tally_sync.stock.index',
            'admin.tally_sync.stock.movement',
        ],
        'sort' => 7,
    ],
    [
        'key' => 'tally_sync.stock.mapping',
        'name' => 'tally_sync::app.acl.stock-mapping',
        'route' => [
            'admin.tally_sync.stock.mapping.index',
            'admin.tally_sync.stock.mapping.store',
            'admin.tally_sync.stock.mapping.destroy',
            'admin.tally_sync.stock.mapping.sync',
        ],
        'sort' => 1,
    ],
    [
        'key' => 'tally_sync.parties',
        'name' => 'tally_sync::app.acl.parties',
        'route' => [
            'admin.tally_sync.parties.index',
            'admin.tally_sync.parties.view',
            'admin.tally_sync.parties.statement',
            'admin.tally_sync.parties.notes.store',
            'admin.tally_sync.parties.favourite',
            'admin.tally_sync.receivables.index',
        ],
        'sort' => 8,
    ],
    [
        'key' => 'tally_sync.reminders',
        'name' => 'tally_sync::app.acl.reminders',
        'route' => [
            'admin.tally_sync.reminders.index',
            'admin.tally_sync.reminders.send',
            'admin.tally_sync.reminders.rules.store',
            'admin.tally_sync.reminders.rules.update',
            'admin.tally_sync.reminders.rules.toggle',
            'admin.tally_sync.reminders.rules.destroy',
        ],
        'sort' => 9,
    ],
    [
        'key' => 'tally_sync.backups',
        'name' => 'tally_sync::app.acl.backups',
        'route' => [
            'admin.tally_sync.backups.index',
            'admin.tally_sync.backups.download',
            'admin.tally_sync.backups.recovery_card',
        ],
        'sort' => 10,
    ],
    [
        'key' => 'tally_sync.backups.manage',
        'name' => 'tally_sync::app.acl.backups-manage',
        'route' => [
            'admin.tally_sync.backups.trigger',
            'admin.tally_sync.backups.policy',
            'admin.tally_sync.backups.pin',
            'admin.tally_sync.backups.share',
        ],
        'sort' => 1,
    ],
    [
        'key' => 'tally_sync.audit_logs',
        'name' => 'tally_sync::app.acl.audit-logs',
        'route' => [
            'admin.tally_sync.audit_logs.index',
            'admin.tally_sync.audit_logs.xml',
        ],
        'sort' => 11,
    ],
    [
        'key' => 'tally_sync.team_access',
        'name' => 'tally_sync::app.acl.team-access',
        'route' => [
            'admin.tally_sync.team_access.index',
            'admin.tally_sync.team_access.update',
            'admin.tally_sync.team_access.destroy',
        ],
        'sort' => 12,
    ],
    [
        'key' => 'tally_sync.advanced_settings',
        'name' => 'tally_sync::app.acl.advanced-settings',
        'route' => [
            'admin.tally_sync.settings.index',
            'admin.tally_sync.settings.update',
            'admin.tally_sync.setup.rotate_token',
            'admin.tally_sync.setup.revoke_agent',
        ],
        'sort' => 13,
    ],
    [
        'key' => 'tally_sync.purge',
        'name' => 'tally_sync::app.acl.purge',
        'route' => [
            'admin.tally_sync.companies.purge',
        ],
        'sort' => 14,
    ],
    [
        'key' => 'tally_sync.price_override',
        'name' => 'tally_sync::app.acl.price-override',
        'route' => [
            'admin.tally_sync.stock.price_override',
        ],
        'sort' => 15,
    ],
    [
        'key' => 'tally_sync.cancel_external',
        'name' => 'tally_sync::app.acl.cancel-external',
        'route' => [
            'admin.tally_sync.vouchers.cancel_external',
        ],
        'sort' => 16,
    ],
];
