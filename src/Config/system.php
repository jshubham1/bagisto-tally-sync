<?php

return [
    [
        'key' => 'tally_sync',
        'name' => 'tally_sync::app.system.title',
        'info' => 'tally_sync::app.system.info',
        'sort' => 9,
    ],
    [
        'key' => 'tally_sync.general',
        'name' => 'tally_sync::app.system.general.title',
        'info' => 'tally_sync::app.system.general.info',
        'icon' => 'settings/store.svg',
        'sort' => 1,
    ],
    [
        'key' => 'tally_sync.general.settings',
        'name' => 'tally_sync::app.system.general.settings.title',
        'info' => 'tally_sync::app.system.general.settings.info',
        'sort' => 1,
        'fields' => [
            [
                'name' => 'enabled',
                'title' => 'tally_sync::app.system.general.settings.enabled',
                'type' => 'boolean',
                'default' => 1,
            ],
            [
                'name' => 'default_posting_mode',
                'title' => 'tally_sync::app.system.general.settings.default-posting-mode',
                'type' => 'select',
                'default' => 'optional',
                'options' => [
                    [
                        'title' => 'tally_sync::app.system.general.settings.mode-optional',
                        'value' => 'optional',
                    ],
                    [
                        'title' => 'tally_sync::app.system.general.settings.mode-regular',
                        'value' => 'regular',
                    ],
                ],
            ],
            [
                'name' => 'backup_disk',
                'title' => 'tally_sync::app.system.general.settings.backup-disk',
                'type' => 'text',
                'default' => 'private',
            ],
            [
                'name' => 'agent_download_url',
                'title' => 'tally_sync::app.system.general.settings.agent-download-url',
                'type' => 'text',
                'default' => 'https://github.com/opentally/opentally-bridge/releases/latest',
            ],
        ],
    ],
];
