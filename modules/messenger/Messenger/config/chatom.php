<?php

declare(strict_types=1);

return [
    'push' => [
        'delivery_mode' => env('CHATOM_PUSH_DELIVERY_MODE', 'durable'),
        'destination_revisions' => [],
    ],

    'wire' => [
        'app_id' => env('CHATOM_WIRE_APP_ID', 'flexcrm-comms'),
    ],

    'unsafe' => [
        'allow_in_production' => false,
    ],

    'route' => [
        'core_enabled' => false,
        'enabled' => false,
        'disabled_groups' => ['chatom.attachments.api'],
        'prefix' => 'api/v1/chatom',
        'middleware' => ['api', 'flexcrm.tenant.context'],
        'endpoints' => ['presence', 'typing', 'search'],
    ],

    'broadcasting' => [
        'max_payload_bytes' => (int) env('CHATOM_BROADCAST_MAX_PAYLOAD_BYTES', 8192),
    ],

    'actors' => [
        'user_model' => \Illuminate\Foundation\Auth\User::class,
        'providers' => [
            \FlexCrm\Modules\Messenger\Infrastructure\Chatom\PrincipalActorProvider::class,
        ],
    ],

    'table_names' => [],
    'models' => [],

    'ids' => [
        'default' => 'uuid7',
    ],

    'drivers' => [
        'broadcast' => 'echo',
        'storage' => 'vaulter_pointer',
        'push' => env('CHATOM_PUSH', 'null'),
        'search' => env('CHATOM_SEARCH', 'null'),
        'presence' => env('CHATOM_PRESENCE', 'redis'),
    ],

    'presence' => [
        'heartbeat_ttl' => 45, // 20s heartbeat, `prs:{acc}:{uid}` EX 45
        'typing_ttl' => 6,     // `typ:{ch}:{uid}` EX 6, suppressed above 200 listeners
    ],

    'pagination' => [
        'default_limit' => 50,
        'max_limit' => 100,
    ],

    // Strictly flat list of `ChatSpaceProvider` FQCNs (survives `php artisan config:cache`).
    'spaces' => [
        \FlexCrm\Modules\Messenger\Infrastructure\Chatom\Spaces\MessengerSpaceProvider::class,
        \FlexCrm\Modules\Messenger\Infrastructure\Chatom\Spaces\EntityDiscussionsSpaceProvider::class,
        \FlexCrm\Modules\Messenger\Infrastructure\Chatom\Spaces\OmnichannelSpaceProvider::class,
    ],

    'default_space' => \FlexCrm\Modules\Messenger\Infrastructure\Chatom\Spaces\MessengerSpaceProvider::class,

    // S21: `packman.schema.auto_load_migrations = false`; migrations generated into host `database/migrations/` for schema `comms`.
    'migrations' => [
        'path' => null,
    ],

    'extra_data' => [
        'enabled' => true,
    ],

    'messages' => [
        'unsafe_unbounded' => false,
        'max_length' => 4000,
        'max_nodes' => 5000,
        'max_content_bytes' => 65536,
        'max_depth' => 64,
    ],

    'content_filters' => [
        'blocklist' => [],
    ],

    // Pure array definitions ONLY (`ChannelTypeDefinition::fromArray()`) — NO `'preset'` key, NO FQCNs!
    'channel_types' => [
        'company_direct' => [
            'typing_events' => true,
            'read_events' => true,
            'reactions' => true,
            'threads' => true,
            'slow_mode_seconds' => 0,
            'grants' => [
                'owner' => ['send_message', 'edit_own_message', 'delete_own_message', 'pin_message', 'add_reaction'],
                'member' => ['send_message', 'edit_own_message', 'delete_own_message', 'pin_message', 'add_reaction'],
            ],
        ],
        'group_dm' => [
            'typing_events' => true,
            'read_events' => true,
            'reactions' => true,
            'threads' => true,
            'slow_mode_seconds' => 0,
            'grants' => [
                'owner' => ['send_message', 'edit_own_message', 'delete_own_message', 'delete_any_message', 'add_members', 'remove_members', 'update_channel', 'pin_message', 'add_reaction'],
                'moderator' => ['send_message', 'edit_own_message', 'delete_own_message', 'add_members', 'pin_message', 'add_reaction'],
                'member' => ['send_message', 'edit_own_message', 'delete_own_message', 'add_reaction'],
            ],
        ],
        'team_public' => [
            'typing_events' => true,
            'read_events' => true,
            'reactions' => true,
            'threads' => true,
            'slow_mode_seconds' => 0,
            'grants' => [
                'owner' => ['send_message', 'edit_own_message', 'delete_own_message', 'delete_any_message', 'add_members', 'remove_members', 'update_channel', 'pin_message', 'mute_members', 'add_reaction'],
                'moderator' => ['send_message', 'edit_own_message', 'delete_own_message', 'delete_any_message', 'add_members', 'remove_members', 'pin_message', 'mute_members', 'add_reaction'],
                'member' => ['send_message', 'edit_own_message', 'delete_own_message', 'add_reaction'],
            ],
        ],
        'team_private' => [
            'typing_events' => true,
            'read_events' => true,
            'reactions' => true,
            'threads' => true,
            'slow_mode_seconds' => 0,
            'grants' => [
                'owner' => ['send_message', 'edit_own_message', 'delete_own_message', 'delete_any_message', 'add_members', 'remove_members', 'update_channel', 'pin_message', 'mute_members', 'add_reaction'],
                'moderator' => ['send_message', 'edit_own_message', 'delete_own_message', 'delete_any_message', 'add_members', 'remove_members', 'pin_message', 'mute_members', 'add_reaction'],
                'member' => ['send_message', 'edit_own_message', 'delete_own_message', 'add_reaction'],
            ],
        ],
        'entity_bound' => [
            'typing_events' => true,
            'read_events' => true,
            'reactions' => true,
            'threads' => true,
            'slow_mode_seconds' => 0,
            'grants' => [
                'owner' => ['send_message', 'edit_own_message', 'delete_own_message', 'delete_any_message', 'pin_message', 'add_reaction'],
                'member' => ['send_message', 'edit_own_message', 'delete_own_message', 'add_reaction'],
            ],
        ],
        'omnichannel' => [
            'typing_events' => false,
            'read_events' => true,
            'reactions' => false,
            'threads' => false,
            'slow_mode_seconds' => 0,
            'grants' => [
                'owner' => ['send_message', 'edit_own_message', 'delete_own_message', 'update_channel'],
                'moderator' => ['send_message', 'edit_own_message', 'delete_own_message'],
                'member' => ['send_message'],
                'guest' => ['send_message'],
            ],
        ],
        'announcement' => [
            'typing_events' => false,
            'read_events' => true,
            'reactions' => true,
            'threads' => false,
            'slow_mode_seconds' => 0,
            'grants' => [
                'owner' => ['send_message', 'edit_own_message', 'delete_any_message', 'add_members', 'remove_members', 'update_channel', 'pin_message', 'add_reaction'],
                'moderator' => ['send_message', 'delete_any_message', 'pin_message', 'add_reaction'],
                'member' => ['add_reaction'],
            ],
        ],
    ],

    'plugins' => [
        // `chatom-webhooks` disabled in Messenger/Entity/Omni per ADR-045.
        'disabled' => ['chatom.webhooks'],
    ],

    'operations' => [],

    'audit' => [
        'enabled' => true,
        'destination' => 'core.database',
    ],

    'search_projection' => [
        'generation' => 1,
    ],

    // Implements real `Chatom\Spaces\Contracts\TenantContext` (isolates cache keys, WS channel names & queued jobs).
    'tenancy' => [
        'context' => \FlexCrm\Modules\Messenger\Infrastructure\Chatom\FlexCrmChatomTenantContext::class,
    ],

    'http' => [
        'space_selector' => null,
    ],
];
