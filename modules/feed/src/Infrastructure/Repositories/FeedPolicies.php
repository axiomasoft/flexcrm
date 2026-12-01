<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\Repositories;

use Illuminate\Database\Connection;

final class FeedPolicies
{
    public const string ACCOUNT = "(SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL";
    public const string COMPANY = "(SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)";
    public const string VISIBLE = "(SELECT NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''))::uuid[]";
    public const string MODE = "(SELECT pg_catalog.current_setting('flexcrm.company_mode', true))";
    public const string ACTOR = "(SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid)";
    public const string ROLE = "(SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid)";
    public const string SERVICE_ROLES = 'comms_social_runtime, comms_social_worker';
    public const string MAINTENANCE_ROLES = 'comms_social_maintenance, comms_social_migrator';
    public const string SYSTEM_PREDICATE = self::ACCOUNT.' AND '.self::MODE." = 'system'";
    public const string DENY = self::ACCOUNT.' AND false';

    public function install(Connection $db): void
    {
        foreach (FeedSchema::TABLES as $table) {
            $qualified = 'social.'.$table;
            self::enable($db, $qualified);
            self::systemPolicy($db, $qualified);
            $visible = self::companyPredicate("{$table}.company_id", true);
            $active = self::companyPredicate("{$table}.company_id", false);
            $user = self::ACTOR.' IS NOT NULL AND '.self::ROLE.' IS NOT NULL';
            $worker = "current_user = 'comms_social_worker'";
            $trusted = self::ACCOUNT." AND ({$worker} OR ({$user}))";
            $audience = $this->audience($table);
            if (in_array($table, ['feed_post_meta', 'feed_announcement_targets', 'feed_polls', 'feed_poll_ballots', 'feed_poll_ephemeral_keys'], true)) {
                $audience = "({$worker}) OR ({$audience})";
            }
            $read = "({$visible}) AND ({$audience})";
            $write = "({$active}) AND (".$this->writeAudience($table).')';
            $commands = $this->commands($table);
            foreach (['SELECT', 'INSERT', 'UPDATE', 'DELETE'] as $command) {
                if (!isset($commands[$command])) {
                    self::denyCommand($db, $qualified, $command);
                    continue;
                }
                $predicate = match ($command) {
                    'SELECT' => $read,
                    'INSERT' => $write,
                    default => "({$read}) AND ({$write})",
                };
                if (in_array($table, ['feed_announcements_ack', 'feed_poll_participation'], true)
                    || ($table === 'feed_poll_public_votes' && $command !== 'SELECT')) {
                    $predicate .= ' AND user_id = '.self::ACTOR;
                }
                if ($table === 'feed_announcement_targets' && $command === 'UPDATE') {
                    $predicate .= " AND ({$worker} OR user_id = ".self::ACTOR.')';
                }
                self::policy($db, $qualified, $command, $commands[$command], "{$trusted} AND ({$predicate})");
            }
        }
        $db->unprepared(<<<'SQL'
            REVOKE UPDATE ON social.feed_post_meta FROM comms_social_runtime;
            GRANT UPDATE (scheduled_mask) ON social.feed_post_meta TO comms_social_runtime;
            REVOKE UPDATE ON social.feed_polls FROM comms_social_runtime, comms_social_worker;
            GRANT UPDATE (total_voters) ON social.feed_polls TO comms_social_runtime;
            GRANT UPDATE (closed_at) ON social.feed_polls TO comms_social_worker;
            REVOKE UPDATE ON social.feed_announcement_targets FROM comms_social_runtime;
            GRANT UPDATE (status, acknowledged_at, next_reminder_at) ON social.feed_announcement_targets TO comms_social_runtime;
            REVOKE UPDATE ON social.feed_poll_ballots FROM comms_social_runtime, comms_social_worker;
            GRANT UPDATE (ballot_token_hash) ON social.feed_poll_ballots TO comms_social_worker;
            REVOKE UPDATE ON social.feed_poll_ephemeral_keys FROM comms_social_runtime, comms_social_worker;
            GRANT UPDATE (ciphertext, destroyed_at) ON social.feed_poll_ephemeral_keys TO comms_social_worker;
            SQL);
    }

    public static function companyPredicate(string $column, bool $read): string
    {
        $visible = "{$column} = ANY (".self::VISIBLE.')';
        $company = $read ? $visible : "{$column} = ".self::COMPANY." AND {$visible}";
        return "({$company}) OR ({$column} IS NULL AND ".self::MODE." = 'holding_all')";
    }

    public static function enable(Connection $db, string $table): void
    {
        $db->unprepared("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY;
            ALTER TABLE {$table} FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON {$table} FROM PUBLIC, ".self::SERVICE_ROLES);
    }

    public static function systemPolicy(Connection $db, string $table): void
    {
        $db->unprepared("CREATE POLICY tenant_system ON {$table} FOR ALL TO ".self::MAINTENANCE_ROLES
            .' USING ('.self::SYSTEM_PREDICATE.') WITH CHECK ('.self::SYSTEM_PREDICATE.')');
    }

    public static function denyCommand(Connection $db, string $table, string $command): void
    {
        $suffix = strtolower($command);
        $withCheck = $command === 'UPDATE' ? ' WITH CHECK (false)' : '';
        $db->unprepared("CREATE POLICY tenant_deny_{$suffix} ON {$table} FOR {$command} TO PUBLIC USING ("
            .self::DENY."){$withCheck};
            REVOKE {$command} ON {$table} FROM ".self::SERVICE_ROLES.', PUBLIC');
    }

    public static function policy(Connection $db, string $table, string $command, string $roles, string $predicate): void
    {
        $name = 'tenant_'.strtolower($command);
        $using = $command === 'INSERT' ? '' : "USING ({$predicate})";
        $check = in_array($command, ['INSERT', 'UPDATE'], true) ? "WITH CHECK ({$predicate})" : '';
        $db->unprepared("CREATE POLICY {$name} ON {$table} FOR {$command} TO {$roles} {$using} {$check};
            GRANT {$command} ON {$table} TO {$roles}");
    }

    private function audience(string $table): string
    {
        return match ($table) {
            'feed_post_meta', 'feed_stream_entries' => $this->postAudience(),
            'feed_backend_bindings' => "entity_kind = 'post' AND ".$this->parentPost($table, 'canonical_id'),
            'feed_post_mentions', 'feed_announcement_targets', 'feed_announcements_ack', 'feed_post_discussions', 'feed_polls' => $this->parentPost($table, 'post_id'),
            'activity_stream_entries' => $this->activityAudience(),
            default => "EXISTS (SELECT 1 FROM social.feed_polls p WHERE p.poll_id = {$table}.poll_id
                AND p.company_id IS NOT DISTINCT FROM {$table}.company_id)",
        };
    }

    private function postAudience(): string
    {
        return 'social.can_read_feed_audience_v1(company_id, surface_kind, dept_path, group_id)';
    }

    private function parentPost(string $table, string $column): string
    {
        return "EXISTS (SELECT 1 FROM social.feed_post_meta p WHERE p.post_id = {$table}.{$column}
            AND p.company_id IS NOT DISTINCT FROM {$table}.company_id)";
    }

    private function writeAudience(string $table): string
    {
        return match ($table) {
            'feed_poll_ballots' => "EXISTS (SELECT 1 FROM social.feed_polls p WHERE p.poll_id = feed_poll_ballots.poll_id
                AND p.company_id IS NOT DISTINCT FROM feed_poll_ballots.company_id AND p.is_anonymous)",
            'feed_announcement_targets', 'feed_polls', 'feed_poll_ephemeral_keys' =>
                "(current_user = 'comms_social_worker') OR (".$this->audience($table).')',
            'feed_post_meta' => 'author_id = '.self::ACTOR.' AND '.$this->postAudience().
                " AND (surface_kind <> 'dept.feed' OR social.feed_department_matches_v1(company_id, surface_target_id, dept_path))",
            'feed_stream_entries' => "EXISTS (SELECT 1 FROM social.feed_post_meta p WHERE p.post_id = feed_stream_entries.post_id
                AND p.company_id IS NOT DISTINCT FROM feed_stream_entries.company_id
                AND p.surface_kind = feed_stream_entries.surface_kind AND p.author_id = feed_stream_entries.author_id
                AND p.group_id IS NOT DISTINCT FROM feed_stream_entries.group_id
                AND p.dept_path IS NOT DISTINCT FROM feed_stream_entries.dept_path
                AND p.kind = feed_stream_entries.kind AND p.requires_ack = feed_stream_entries.requires_ack)",
            'feed_announcements_ack' => "EXISTS (SELECT 1 FROM social.feed_announcement_targets t
                WHERE t.post_id = feed_announcements_ack.post_id AND t.user_id = feed_announcements_ack.user_id
                  AND t.company_id IS NOT DISTINCT FROM feed_announcements_ack.company_id AND t.status = 'pending')",
            'activity_stream_entries' => "current_user = 'comms_social_worker' AND source_domain IN ('social','crm','vaulter')",
            default => $this->audience($table),
        };
    }

    private function activityAudience(): string
    {
        return "(visibility_scope = 'personal' AND recipient_user_id = ".self::ACTOR.")
            OR (visibility_scope = 'company' AND company_id IS NOT NULL)
            OR (visibility_scope = 'department' AND social.can_read_feed_audience_v1(company_id, 'dept.feed', dept_path, NULL))
            OR (visibility_scope = 'group' AND social.can_read_feed_audience_v1(company_id, 'group.feed', NULL, group_id))";
    }

    /** @return array<string,string> */
    private function commands(string $table): array
    {
        $both = self::SERVICE_ROLES;
        $worker = 'comms_social_worker';
        $runtime = 'comms_social_runtime';
        return match ($table) {
            'activity_stream_entries' => ['SELECT' => $both, 'INSERT' => $worker],
            'feed_announcements_ack' => ['SELECT' => $both, 'INSERT' => $runtime],
            'feed_post_meta', 'feed_polls' => ['SELECT' => $both, 'INSERT' => $runtime, 'UPDATE' => $both],
            'feed_poll_ephemeral_keys' => ['SELECT' => $both, 'INSERT' => $runtime, 'UPDATE' => $worker],
            'feed_announcement_targets' => ['SELECT' => $both, 'INSERT' => $both, 'UPDATE' => $both],
            'feed_poll_ballots' => ['SELECT' => $both, 'INSERT' => $runtime, 'DELETE' => $runtime, 'UPDATE' => $worker],
            'feed_poll_public_votes' => ['SELECT' => $both, 'INSERT' => $runtime, 'DELETE' => $runtime],
            default => ['SELECT' => $both, 'INSERT' => $runtime],
        };
    }
}
