<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Domain;

use InvalidArgumentException;

/**
 * Canonical specification for the 33 fixed PostgreSQL 19 cluster roles,
 * schema ownership maps, SECURITY DEFINER policies, and identifier quoting.
 */
final class ClusterRoleCatalog
{
    /** @var list<string> */
    public const array CELL_PREFIXES = ['cp', 'crm_core', 'office_files', 'messenger', 'feed', 'ai_gateway'];

    public const array TENANT_ROLE_PREFIXES = [
        'crm' => 'crm_core',
        'files' => 'office_files',
        'messenger' => 'messenger',
        'feed' => 'feed',
        'ai' => 'ai_gateway',
    ];

    /** @var list<string> */
    public const array UTILITY_ROLES = ['org_tree_reader', 'flexcrm_archiver', 'flexcrm_replicator'];

    /** @var list<string> */
    public const array PARTITIONED_TENANT_SCHEMAS = ['crm', 'feed', 'audit', 'integration'];

    /** @var array<string, string> */
    public const array TENANT_SCHEMA_OWNERS = [
        'org' => 'crm_core', 'access' => 'crm_core', 'crm' => 'crm_core', 'tasks' => 'crm_core',
        'office_ops' => 'crm_core', 'commerce' => 'crm_core', 'vert_construction' => 'crm_core',
        'files' => 'office_files', 'messenger' => 'messenger', 'notifications' => 'messenger',
        'feed' => 'feed', 'audit' => 'feed', 'integration' => 'feed',
        'ai' => 'ai_gateway', 'ai_agt' => 'ai_gateway', 'ai_knk' => 'ai_gateway', 'ai_pxm' => 'ai_gateway',
    ];

    /** @var array<string, string> */
    public const array CONTROL_SCHEMA_OWNERS = [
        'provisioning' => 'cp', 'identity' => 'cp', 'entitlements' => 'cp',
        'billing' => 'cp', 'ai_metering' => 'cp', 'cp_integration' => 'cp',
    ];

    /** @var list<string> */
    public const array TENANT_MIGRATOR_ROLES = [
        'crm_core_migrator', 'office_files_migrator', 'messenger_migrator', 'feed_migrator', 'ai_gateway_migrator',
    ];

    /** @var list<string> */
    public const array TENANT_RUNTIME_CALLERS = [
        'crm_core_runtime', 'crm_core_worker', 'office_files_runtime', 'office_files_worker',
        'messenger_runtime', 'messenger_worker', 'feed_runtime', 'feed_worker',
        'ai_gateway_runtime', 'ai_gateway_worker',
    ];

    /** @var array<string, array{string, list<string>}> */
    public const array DEFINER_POLICIES = [
        'org.resolve_visible_companies(uuid,uuid,text)' => ['org_tree_reader', [...self::TENANT_RUNTIME_CALLERS, 'crm_core_maintenance']],
        'org.trg_org_tree_bump_epoch()' => ['org_tree_reader', ['crm_core_owner', 'crm_core_migrator']],
        'org.trg_org_departments_closure_insert_fn()' => ['org_tree_reader', ['crm_core_owner', 'crm_core_migrator']],
        'org.trg_org_departments_closure_reparent_fn()' => ['org_tree_reader', ['crm_core_owner', 'crm_core_migrator']],
        'access.trg_acc_roles_invalidate_sessions()' => ['org_tree_reader', ['crm_core_owner', 'crm_core_migrator']],
        'access.trg_acc_roles_check_company_change()' => ['org_tree_reader', ['crm_core_owner', 'crm_core_migrator']],
        'access.trg_acc_ura_check_role_company()' => ['org_tree_reader', ['crm_core_owner', 'crm_core_migrator']],
        'access.trg_acc_role_permissions_guard()' => ['org_tree_reader', ['crm_core_owner', 'crm_core_migrator']],
        'access.trg_acc_ura_prevent_last_owner()' => ['org_tree_reader', ['crm_core_owner', 'crm_core_migrator']],
        'access.trg_acc_ura_change()' => ['org_tree_reader', ['crm_core_owner', 'crm_core_migrator']],
        'access.init_tenant_tx_ctx_v1(uuid,uuid,text,uuid,uuid,text,text,uuid,text)' => ['org_tree_reader', self::TENANT_RUNTIME_CALLERS],
        'access.verify_epoch_fence_v1(text,uuid,text,text,uuid,bigint,bigint,bigint)' => ['org_tree_reader', self::TENANT_RUNTIME_CALLERS],
        'access.consume_entity_quota_v1(text,text,numeric,numeric)' => ['org_tree_reader', self::TENANT_RUNTIME_CALLERS],
        'access.consume_account_quota_v1(text,text,numeric,numeric)' => ['org_tree_reader', self::TENANT_RUNTIME_CALLERS],
        'tasks.claim_wakeup_batch_v1(text,text[],integer,integer)' => ['org_tree_reader', ['crm_core_worker']],
        'tasks.renew_wakeup_lease_v1(uuid,text,bigint,integer)' => ['org_tree_reader', ['crm_core_worker']],
        'tasks.complete_wakeup_v1(uuid,text,bigint,text,timestamp with time zone,text)' => ['org_tree_reader', ['crm_core_worker']],
        'files.extend_legal_hold_v1(uuid,timestamp with time zone,smallint,text)' => ['org_tree_reader', ['office_files_runtime', 'office_files_worker']],
        'files.release_expired_legal_hold_v1(uuid,text)' => ['org_tree_reader', ['office_files_runtime', 'office_files_worker']],
        'files.break_glass_release_legal_hold_v1(uuid,uuid,uuid,text,text)' => ['org_tree_reader', ['office_files_maintenance']],
        'feed.can_read_feed_audience_v1(uuid,text,ext.ltree,uuid)' => ['org_tree_reader', ['feed_runtime', 'feed_worker']],
        'feed.feed_department_matches_v1(uuid,uuid,ext.ltree)' => ['org_tree_reader', ['feed_runtime', 'feed_owner', 'feed_worker']],
        'feed.search_feed_ids_v1(text,integer)' => ['org_tree_reader', ['feed_runtime']],
        'feed.feed_announcement_audience_v1(uuid)' => ['org_tree_reader', ['feed_runtime', 'feed_worker']],
        'feed.sync_feed_announcement_membership_v1(uuid,text)' => ['org_tree_reader', ['feed_worker']],
        'feed.search_feed_ids_v1(text,ext.ltree[],uuid[],integer)' => ['org_tree_reader', ['feed_runtime', 'feed_worker']],
        'notifications.can_subscribe_realtime_scope_v1(text,uuid)' => ['org_tree_reader', ['messenger_runtime']],
    ];

    /** @var array<string, array<string, string>> */
    private const array ROLE_TIMEOUTS = [
        '_owner' => [],
        '_migrator' => ['statement_timeout' => '60s', 'lock_timeout' => '2s', 'idle_in_transaction_session_timeout' => '30s'],
        '_maintenance' => ['statement_timeout' => '60s', 'lock_timeout' => '2s', 'idle_in_transaction_session_timeout' => '30s'],
        '_runtime' => ['statement_timeout' => '5s', 'lock_timeout' => '1s', 'idle_in_transaction_session_timeout' => '10s', 'transaction_timeout' => '30s'],
        '_worker' => ['statement_timeout' => '30s', 'lock_timeout' => '2s', 'idle_in_transaction_session_timeout' => '15s', 'transaction_timeout' => '60s'],
    ];

    /**
     * @return array<string, array{
     *     name: string, kind: 'cell'|'utility', login: bool, inherit: bool,
     *     bypassrls: bool, replication: bool, member_of: ?string, timeouts: array<string, string>
     * }>
     */
    public static function roleDefinitions(): array
    {
        $roles = [];
        foreach (self::CELL_PREFIXES as $prefix) {
            foreach (self::ROLE_TIMEOUTS as $suffix => $timeouts) {
                $name = $prefix.$suffix;
                $roles[$name] = [
                    'name' => $name, 'kind' => 'cell', 'login' => $suffix !== '_owner',
                    'inherit' => in_array($suffix, ['_migrator', '_maintenance'], true),
                    'bypassrls' => false, 'replication' => false,
                    'member_of' => $suffix === '_migrator' ? $prefix.'_owner' : null,
                    'timeouts' => $timeouts,
                ];
            }
        }
        $roles['org_tree_reader'] = [
            'name' => 'org_tree_reader', 'kind' => 'utility', 'login' => false, 'inherit' => false,
            'bypassrls' => true, 'replication' => false, 'member_of' => null, 'timeouts' => [],
        ];
        $roles['flexcrm_archiver'] = [
            'name' => 'flexcrm_archiver', 'kind' => 'utility', 'login' => true, 'inherit' => false,
            'bypassrls' => true, 'replication' => false, 'member_of' => null, 'timeouts' => [],
        ];
        $roles['flexcrm_replicator'] = [
            'name' => 'flexcrm_replicator', 'kind' => 'utility', 'login' => true, 'inherit' => false,
            'bypassrls' => true, 'replication' => true, 'member_of' => null, 'timeouts' => [],
        ];

        return $roles;
    }

    /** @return list<string> */
    public static function allRoles(): array
    {
        return array_keys(self::roleDefinitions());
    }

    /** @return list<string> */
    public static function loginRoleNames(): array
    {
        $logins = [];
        foreach (self::roleDefinitions() as $name => $spec) {
            if ($spec['login']) {
                $logins[] = $name;
            }
        }

        return $logins;
    }

    public static function asBool(mixed $value): bool
    {
        return in_array($value, [true, 't', 1, '1'], true);
    }

    public static function catalogIdentifier(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }

    public static function quoteIdent(string $identifier): string
    {
        if (preg_match('/\A[a-z_][a-z0-9_]{0,62}\z/', $identifier) !== 1) {
            throw new InvalidArgumentException("Invalid PostgreSQL identifier: {$identifier}");
        }

        return '"'.$identifier.'"';
    }
}
