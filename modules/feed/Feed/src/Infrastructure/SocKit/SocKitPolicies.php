<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\SocKit;

use FlexCrm\Modules\Feed\Infrastructure\Repositories\FeedPolicies;
use Illuminate\Database\Connection;

final class SocKitPolicies
{
    public function install(Connection $db): void
    {
        foreach (SocKitPanelMigration::TABLES as $entity) {
            $table = 'sck_'.$entity;
            $qualified = 'feed.'.$table;
            FeedPolicies::enable($db, $qualified);
            FeedPolicies::systemPolicy($db, $qualified);

            foreach (['SELECT', 'INSERT', 'UPDATE', 'DELETE'] as $command) {
                $scope = $this->scope($entity, $table, $command === 'SELECT');
                $actor = "(current_user = 'feed_worker' OR (".FeedPolicies::ACTOR.' IS NOT NULL AND '
                    .FeedPolicies::ROLE.' IS NOT NULL))';
                FeedPolicies::policy($db, $qualified, $command, FeedPolicies::SERVICE_ROLES,
                    FeedPolicies::ACCOUNT." AND {$actor} AND ({$scope})");
            }
        }
    }

    private function scope(string $entity, string $table, bool $read): string
    {
        $company = static fn (string $key): string => "(CASE WHEN split_part({$key}, ':', 1) ~ '^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$'
            THEN split_part({$key}, ':', 1)::uuid END)";
        $predicate = static function (string $type, string $key) use ($read, $company): string {
            $id = $company($key);
            return "({$type} IN ('company', 'group') AND {$id} IS NOT NULL AND (".FeedPolicies::companyPredicate($id, $read)."))
                OR ({$type} = 'holding' AND {$key} = (SELECT current_setting('flexcrm.account_id', true))
                    AND ".FeedPolicies::MODE." = 'holding_all')";
        };

        return match ($entity) {
            'group_members' => "EXISTS (SELECT 1 FROM feed.sck_groups g WHERE g.id = {$table}.group_id
                AND (".$predicate('g.host_type', 'g.host_key').'))',
            'post_revisions' => "EXISTS (SELECT 1 FROM feed.sck_posts p WHERE p.id = {$table}.post_id
                AND (".$predicate('p.host_type', 'p.host_key').'))',
            // Receipt scope is recorded in the immutable operation context.
            'receipts' => "actor_ref = 'user:' || ".FeedPolicies::ACTOR."::text AND (".$predicate(
                "split_part({$table}.guard_context::jsonb #>> '{surface,host}', ':', 1)",
                "substr({$table}.guard_context::jsonb #>> '{surface,host}', strpos({$table}.guard_context::jsonb #>> '{surface,host}', ':') + 1)",
            ).')',
            default => $predicate("{$table}.host_type", "{$table}.host_key"),
        };
    }
}
