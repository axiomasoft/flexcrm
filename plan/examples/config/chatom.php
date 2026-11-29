<?php

declare(strict_types=1);

/**
 * Canonical `axiomasoft/chatom` (`1.0.0`) configuration for `apps/comms-social/config/chatom.php`.
 *
 * STRICTLY CLOSED ALLOWLIST (`Chatom\Configuration\ChatomOptions::ALLOWED_KEYS` — 25 root keys):
 *   ['actors', 'audit', 'broadcasting', 'channel_types', 'content_filters', 'default_space',
 *    'drivers', 'extra_data', 'http', 'ids', 'messages', 'migrations', 'models', 'operations',
 *    'pagination', 'plugins', 'presence', 'push', 'route', 'search_projection', 'spaces',
 *    'table_names', 'tenancy', 'unsafe', 'wire'].
 *
 * Verified Real-Code Contracts & FlexCRM Invariants (`ADR-045`..`ADR-047`, `P0.6`):
 * 1. `spaces` MUST be a flat list of `ChatSpaceProvider` FQCNs (zero closures, zero associative maps)
 *    so it survives `php artisan config:cache`. FlexCRM registers strictly 3 static prefixed spaces
 *    in PG 19 schema `comms` (36 vendor `chatom_*` tables, 0 `ALTER TABLE` per `O1..O8`):
 *    - `MessengerSpaceProvider` (`messenger`, `chatom_msg_*`): default membership enabled + reactions/threads/polls/attachments.
 *    - `EntityDiscussionsSpaceProvider` (`entity_discussions`, `chatom_ent_*`, `->withoutMembers()`): delegates ACL to source domains.
 *    - `OmnichannelSpaceProvider` (`omnichannel`, `chatom_omni_*`, `->withoutMembers()`): isolates external customer threads + 4-layer whisper barrier.
 * 2. `channel_types` accepts PURE ARRAYS ONLY (`ChannelTypeDefinition::fromArray()`) and MUST NOT
 *    contain a `'preset'` key (verified absent in real `ChannelTypeDefinition::fromReader()`).
 * 3. Custom tenant-prefixed `ChannelNamer` (`FlexCrmChannelNamer implements Chatom\Realtime\Contracts\ChannelNamer`)
 *    is bound in `MessengerServiceProvider` (NOT as an unknown config key!) and returns bare channel names
 *    WITHOUT `private-` (`chatom.tenant.{account_hex}.{space}.{id}.v{acl_version}`) so `LaravelEchoBroadcastDriver`
 *    prefixes `private-` / `presence-` exactly once for Laravel Reverb (`:8081`).
 * 4. `drivers.broadcast` = `'echo'` routes through `Chatom\Realtime\Contracts\BroadcastDriver` + `BroadcastWakeup`
 *    to Laravel Reverb (`apps/comms-social`), backed by pre-ACK `comms.msg_realtime_publish_intents`
 *    (`UNIQUE(source_event_id, recipient_id)`, `submitting -> uncertain`).
 * 5. `drivers.storage` = `'vaulter_pointer'` (extended on `ChatManager` in `MessengerServiceProvider`) stores
 *    ONLY lightweight `vaulter:{nodeId}:{revisionId}:{blobRef}` pointers — never raw binaries or presigned URLs.
 * 6. `tenancy.context` implements real `Chatom\Spaces\Contracts\TenantContext`; L2 holding SQL isolation is
 *    enforced on host `comms.msg_*` tables (`ENABLE + FORCE RLS`, 6 unified `flexcrm.*` GUCs).
 */
return [
    'push' => [
        'delivery_mode' => env('CHATOM_PUSH_DELIVERY_MODE', 'durable'),
        'destination_revisions' => [],
    ],

    'wire' => [
        'app_id' => env('CHATOM_WIRE_APP_ID', 'flexcrm-comms-social'),
    ],

    'unsafe' => [
        'allow_in_production' => false,
    ],

    // Headless package routes disabled: all external REST v1 & MCP operations route through FlexCRM Presentation controllers.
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
        'providers' => [
            \Messenger\Infrastructure\Chatom\FlexCrmPrincipalActorProvider::class,
            \Messenger\Infrastructure\Chatom\FlexCrmBotActorProvider::class,
            \Messenger\Infrastructure\Chatom\FlexCrmExternalContactActorProvider::class,
        ],
        'user_model' => \Messenger\Infrastructure\Models\CommsActorProxy::class,
    ],

    'table_names' => [],
    'models' => [],

    'ids' => [
        'default' => 'uuid7',
    ],

    'drivers' => [
        // Laravel Broadcasting -> Laravel Reverb (`:8081`, Redis 7 scaling, tenant-prefixed via `FlexCrmChannelNamer`).
        'broadcast' => env('CHATOM_BROADCAST', 'echo'),
        // Pointer-only Vaulter CAS driver registered via `ChatManager::extend('vaulter_pointer', ...)`; 0 binary blobs in `comms`.
        'storage' => env('CHATOM_STORAGE', 'vaulter_pointer'),
        'push' => env('CHATOM_PUSH', 'null'),
        // Two-phase ACL-safe search uses host `comms.msg_search_index` (`ENABLE + FORCE RLS` + Phase 2 batch ACL).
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
        \Messenger\Infrastructure\Chatom\Spaces\MessengerSpaceProvider::class,
        \EntityDiscussions\Infrastructure\Chatom\Spaces\EntityDiscussionsSpaceProvider::class,
        \Messenger\Infrastructure\Chatom\Spaces\OmnichannelSpaceProvider::class,
    ],

    'default_space' => \Messenger\Infrastructure\Chatom\Spaces\MessengerSpaceProvider::class,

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
            'attachments' => true,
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
            'attachments' => true,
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
            'attachments' => true,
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
            'attachments' => true,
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
            'attachments' => true,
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
            'attachments' => true,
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
            'attachments' => true,
            'slow_mode_seconds' => 0,
            'grants' => [
                'owner' => ['send_message', 'edit_own_message', 'delete_any_message', 'update_channel', 'pin_message', 'add_reaction'],
                'moderator' => ['send_message', 'delete_any_message', 'pin_message', 'add_reaction'],
                'member' => ['add_reaction'],
            ],
        ],
    ],

    'plugins' => [
        // `chatom-poll` is disabled for anonymous CompanyFeed polls (Safety #5 lives in host `social.feed_poll_*`);
        // `chatom-webhooks` disabled in Messenger/Entity/Omni per ADR-045.
        'disabled' => ['chatom.webhooks'],
    ],

    'operations' => [
        'signal_recorder' => \Messenger\Infrastructure\Chatom\FlexCrmChatomSignalRecorder::class,
        'audit_recorder' => \Messenger\Infrastructure\Chatom\FlexCrmChatomAuditRecorder::class,
    ],

    'audit' => [
        'enabled' => true,
        'destination' => 'core.database',
    ],

    'search_projection' => [
        'destination' => \Messenger\Infrastructure\Chatom\FlexCrmSearchProjectionDestination::class,
        'generation' => 1,
    ],

    // Implements real `Chatom\Spaces\Contracts\TenantContext` (isolates cache keys, WS channel names & queued jobs).
    'tenancy' => [
        'context' => \Messenger\Infrastructure\Chatom\FlexCrmChatomTenantContext::class,
    ],

    'http' => [
        'space_selector' => null,
    ],
];
