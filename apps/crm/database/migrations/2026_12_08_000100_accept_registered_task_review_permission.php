<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    private const string OLD_KEY = "p.permission_key = 'tsk.task.accept' AND p.effect = 'allow'";
    private const string REVIEW_KEYS = <<<'SQL'
        p.permission_key IN ('tsk.task.accept', 'tasks.task.accept') AND p.effect = 'allow'
                    AND NOT EXISTS (
                        SELECT 1 FROM access.acc_role_permissions AS other
                        WHERE other.role_id = p.role_id
                          AND other.permission_key IN ('tsk.task.accept', 'tasks.task.accept')
                          AND other.permission_key <> p.permission_key
                          AND ROW(other.account_id, other.company_id, other.effect, other.data_scope, other.condition_json,
                                  other.field_policy_json, other.stage_scope_json, other.fls_overrides, other.allowed_stage_ids, other.abac_caveat)
                              IS DISTINCT FROM ROW(p.account_id, p.company_id, p.effect, p.data_scope, p.condition_json,
                                  p.field_policy_json, p.stage_scope_json, p.fls_overrides, p.allowed_stage_ids, p.abac_caveat)
                    )
        SQL;

    public function cell(): string { return 'crm'; }
    protected function ownerRole(): string { return 'crm_core_owner'; }
    protected function targetSchema(): string { return 'tasks'; }
    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[0-9a-f]{8}_tpl_v[0-9]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $this->replaceReviewPredicate($db, self::OLD_KEY, self::REVIEW_KEYS, '632e5417b188023e7086ed29d4ed9636e929db500efc744fb994002a22eb0466');
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $this->replaceReviewPredicate($db, self::REVIEW_KEYS, self::OLD_KEY, 'ab2a46d4865b0e7da37cb4f704ce7b0495f00fe6b07a1f82eed453675213e017');
    }

    private function replaceReviewPredicate(ConnectionInterface $db, string $from, string $to, string $expectedHash): void
    {
        $function = $db->selectOne(<<<'SQL'
            SELECT p.prosrc AS body, pg_catalog.pg_get_functiondef(p.oid) AS definition
            FROM pg_catalog.pg_proc AS p
            WHERE p.oid = 'tasks.apply_task_transition(uuid,uuid,bigint,text,text)'::regprocedure
              AND pg_catalog.pg_get_userbyid(p.proowner) = 'crm_core_owner' AND p.prosecdef
              AND p.proconfig = ARRAY['search_path=pg_catalog, tasks, pg_temp']
            SQL, [], false);
        if ($function === null || hash('sha256', $function->body) !== $expectedHash) {
            throw new RuntimeException('Unexpected task transition function or security configuration.');
        }
        $definition = str_replace($from, $to, $function->definition, $count);
        if ($count !== 1) {
            throw new RuntimeException('Expected exactly one task review authorization predicate.');
        }
        $db->unprepared($definition);
    }
};
