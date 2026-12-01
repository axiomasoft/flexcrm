<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Repositories;

use Illuminate\Support\Facades\DB;

final class MessengerRls
{
    public const array TABLES = [
        'msg_channel_scopes',
        'msg_channel_company_grants',
        'msg_member_watermarks',
        'msg_thread_subscriptions',
        'msg_omnichannel_bindings',
        'msg_omnichannel_delivery_log',
        'msg_search_index',
        'msg_retention_policies',
        'msg_attachment_intents',
    ];

    private const string ACCOUNT = "(SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL";
    private const string COMPANY = "(SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)";
    private const string MODE = "(SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_mode', true), ''))";
    private const string VISIBLE = "(SELECT NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''))::uuid[]";
    private const string ACTOR = "(SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid)";
    private const string ROLE = "(SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid)";
    private const string SERVICE_ROLES = 'comms_social_runtime, comms_social_worker';
    private const string MAINTENANCE_ROLES = 'comms_social_worker, comms_social_maintenance';

    public function install(): void
    {
        foreach (self::TABLES as $table) {
            $qualified = 'comms.'.$table;
            DB::unprepared("ALTER TABLE {$qualified} ENABLE ROW LEVEL SECURITY;
                ALTER TABLE {$qualified} FORCE ROW LEVEL SECURITY;
                REVOKE ALL ON {$qualified} FROM PUBLIC, ".self::SERVICE_ROLES);
            [$read, $write, $insert, $delete] = $this->predicates($table);
            $this->policy($qualified, 'read', 'SELECT', self::SERVICE_ROLES, $read);
            $this->policy($qualified, 'insert', 'INSERT', self::SERVICE_ROLES, $insert ?? $write);

            $delivery = $table === 'msg_omnichannel_delivery_log';
            $attachment = $table === 'msg_attachment_intents';
            $this->policy($qualified, 'update', 'UPDATE', $delivery ? 'comms_social_worker' : self::SERVICE_ROLES, $write);
            if (!$delivery && !$attachment) {
                $this->policy($qualified, 'delete', 'DELETE', self::SERVICE_ROLES, $delete ?? $write);
            }

            foreach (['SELECT', 'INSERT', 'UPDATE', 'DELETE'] as $command) {
                $this->policy($qualified, 'system_'.strtolower($command), $command, self::MAINTENANCE_ROLES,
                    self::MODE." = 'system'", requireActor: false);
            }

            DB::unprepared("GRANT SELECT, INSERT ON {$qualified} TO ".self::SERVICE_ROLES);
            DB::unprepared("GRANT UPDATE ON {$qualified} TO ".($delivery ? 'comms_social_worker' : self::SERVICE_ROLES));
            if (!$attachment) {
                DB::unprepared("GRANT DELETE ON {$qualified} TO ".($delivery ? 'comms_social_worker' : self::SERVICE_ROLES));
            }
            DB::unprepared("GRANT SELECT, INSERT, UPDATE, DELETE ON {$qualified} TO comms_social_maintenance");
        }
    }

    /** @return array{string, string, ?string, ?string} Read, update, optional insert and delete overrides. */
    private function predicates(string $table): array
    {
        $visible = "{$table}.company_id = ANY (".self::VISIBLE.')';
        $active = "{$table}.company_id = ".self::COMPANY." AND {$visible}";
        $holding = "{$table}.company_id IS NULL AND ".self::MODE." IN ('scoped', 'holding_subtree', 'holding_all')
            AND ".self::COMPANY." = ANY (".self::VISIBLE.')';
        $holdingAdmin = "{$table}.company_id IS NULL AND ".self::MODE." = 'holding_all'";
        $channelColumn = $table === 'msg_attachment_intents' ? 'channel_id' : 'chatom_channel_id';
        $member = 'EXISTS (SELECT 1 FROM comms.chatom_msg_members AS member
            WHERE member.channel_id = '.$table.'.'.$channelColumn.'
              AND member.actor_type = \'user\' AND member.actor_id = '.self::ACTOR.'::text AND member.left_at IS NULL)';

        if ($table === 'msg_channel_scopes') {
            $visibility = "(visibility_scope = 'holding_dm' OR (visibility_scope = 'holding_shared' AND EXISTS (
                SELECT 1 FROM comms.msg_channel_company_grants AS grant_scope
                WHERE grant_scope.chatom_channel_id = {$table}.{$channelColumn})))";

            return [
                "({$visible}) OR
                    ({$table}.company_id IS NULL AND {$member} AND cardinality(".self::VISIBLE.") > 0 AND {$visibility})",
                "({$active}) OR ({$holding} AND {$member} AND {$visibility})",
                "({$active}) OR ({$holdingAdmin} AND {$member}) OR
                    ({$holding} AND {$member} AND visibility_scope = 'holding_dm' AND channel_kind = 'direct'
                        AND created_by = ".self::ACTOR.')',
                "({$active}) OR ({$holdingAdmin} AND {$member})",
            ];
        }

        [$read, $write] = match ($table) {
            'msg_member_watermarks' => [
                'user_id = '.self::ACTOR." AND {$member} AND ".$this->matchingScope($table),
                'user_id = '.self::ACTOR." AND (({$active}) OR ({$holding})) AND {$member} AND ".$this->matchingScope($table),
            ],
            'msg_thread_subscriptions' => [
                "space_key = 'messenger' AND user_id = ".self::ACTOR." AND {$member} AND ".$this->matchingScope($table),
                "space_key = 'messenger' AND user_id = ".self::ACTOR." AND (({$active}) OR ({$holding})) AND {$member} AND ".$this->matchingScope($table),
            ],
            'msg_search_index' => [
                "space_key = 'messenger' AND {$member} AND ".$this->matchingScope($table),
                "space_key = 'messenger' AND (({$active}) OR ({$holding})) AND {$member} AND ".$this->matchingScope($table),
            ],
            'msg_attachment_intents' => [
                "(state = 'clean' OR actor_id = ".self::ACTOR.") AND {$member} AND ".$this->matchingScope($table, $channelColumn),
                'actor_id = '.self::ACTOR." AND (({$active}) OR ({$holding})) AND {$member} AND ".$this->matchingScope($table, $channelColumn),
            ],
            'msg_omnichannel_delivery_log' => [$active, $active],
            default => [$visible, $active],
        };

        return [$read, $write, null, null];
    }

    private function matchingScope(string $table, string $channelColumn = 'chatom_channel_id'): string
    {
        return "EXISTS (SELECT 1 FROM comms.msg_channel_scopes AS scope
            WHERE scope.chatom_channel_id = {$table}.{$channelColumn}
              AND scope.company_id IS NOT DISTINCT FROM {$table}.company_id)";
    }

    private function policy(string $table, string $name, string $command, string $roles, string $predicate, bool $requireActor = true): void
    {
        $identity = self::ACCOUNT.($requireActor ? ' AND '.self::ACTOR.' IS NOT NULL AND '.self::ROLE.' IS NOT NULL' : '');
        $clause = "({$identity} AND ({$predicate}))";
        $using = $command === 'INSERT' ? '' : " USING {$clause}";
        $check = in_array($command, ['INSERT', 'UPDATE'], true) ? " WITH CHECK {$clause}" : '';
        DB::unprepared("CREATE POLICY messenger_{$name} ON {$table} FOR {$command} TO {$roles}{$using}{$check}");
    }
}
