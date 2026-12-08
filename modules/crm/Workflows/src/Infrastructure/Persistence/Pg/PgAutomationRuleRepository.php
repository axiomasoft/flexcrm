<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Infrastructure\Persistence\Pg;

use Closure;
use FlexCrm\Modules\Workflows\Domain\Contracts\AutomationRuleRepository;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRule;
use FlexCrm\Modules\Workflows\Domain\Enums\AutomationRuleKind;
use Illuminate\Database\ConnectionInterface;

/**
 * PostgreSQL 19 repository for `workflows.automation_rules`.
 */
final readonly class PgAutomationRuleRepository implements AutomationRuleRepository
{
    /** @var Closure(Closure): mixed */
    private Closure $withConnection;

    /**
     * @param ConnectionInterface|(Closure(): ConnectionInterface) $connection
     * @param (Closure(Closure): mixed)|null $withinTenant Runs one repository operation in the verified tenant scope.
     */
    public function __construct(ConnectionInterface|Closure $connection, ?Closure $withinTenant = null)
    {
        $run = $withinTenant ?? static fn (Closure $work): mixed => $work();
        $this->withConnection = static fn (Closure $work): mixed =>
            $run(static fn (): mixed => $work($connection instanceof Closure ? $connection() : $connection));
    }

    public function findById(string $companyId, string $ruleId): ?AutomationRule
    {
        $row = ($this->withConnection)(static fn (ConnectionInterface $db) => $db->selectOne(
            'SELECT * FROM workflows.automation_rules WHERE company_id = ?::uuid AND id = ?::uuid LIMIT 1',
            [$companyId, $ruleId],
            false,
        ));

        return $row !== null ? $this->hydrate((array) $row) : null;
    }

    public function listByCompany(
        string $companyId,
        ?string $entityType = null,
        ?string $boardId = null,
        ?string $stageId = null,
        ?string $status = null,
        int $limit = 100,
    ): array {
        $sql = 'SELECT * FROM workflows.automation_rules WHERE company_id = ?::uuid';
        $bindings = [$companyId];

        if ($entityType !== null && $entityType !== '') {
            $sql .= ' AND entity_type = ?';
            $bindings[] = $entityType;
        }
        if ($boardId !== null && $boardId !== '') {
            $sql .= ' AND board_id = ?::uuid';
            $bindings[] = $boardId;
        }
        if ($stageId !== null && $stageId !== '') {
            $sql .= ' AND stage_id = ?::uuid';
            $bindings[] = $stageId;
        }
        if ($status !== null && $status !== '') {
            $sql .= ' AND status = ?';
            $bindings[] = $status;
        }

        $sql .= ' ORDER BY priority ASC, id ASC LIMIT ?';
        $bindings[] = max(1, min(200, $limit));

        $rows = ($this->withConnection)(static fn (ConnectionInterface $db): array => $db->select($sql, $bindings, false));

        return array_map(fn (mixed $r): AutomationRule => $this->hydrate((array) $r), $rows);
    }

    public function findActiveForTrigger(
        string $companyId,
        string $entityType,
        string $triggerEvent,
        ?string $boardId = null,
        ?string $stageId = null,
    ): array {
        $sql = <<<'SQL'
            SELECT *
            FROM workflows.automation_rules
            WHERE company_id = ?::uuid
              AND entity_type = ?
              AND trigger_event = ?
              AND status = 'active'
            SQL;
        $bindings = [$companyId, $entityType, $triggerEvent];

        if ($boardId !== null) {
            $sql .= ' AND (board_id IS NULL OR board_id = ?::uuid)';
            $bindings[] = $boardId;
        }
        if ($stageId !== null) {
            $sql .= ' AND (stage_id IS NULL OR stage_id = ?::uuid)';
            $bindings[] = $stageId;
        }
        $sql .= ' ORDER BY priority ASC, id ASC';

        $rows = ($this->withConnection)(static fn (ConnectionInterface $db): array => $db->select($sql, $bindings, false));

        return array_map(fn (mixed $r): AutomationRule => $this->hydrate((array) $r), $rows);
    }

    public function save(AutomationRule $rule): AutomationRule
    {
        $pgWatchedFields = '{'.implode(',', array_map(
            static fn (string $f): string => '"'.str_replace('"', '\\"', $f).'"',
            $rule->watchedFields,
        )).'}';

        ($this->withConnection)(static fn (ConnectionInterface $db) => $db->statement(
            <<<'SQL'
            INSERT INTO workflows.automation_rules (
                id, account_id, company_id, name, entity_type, board_id, stage_id,
                priority, rule_kind, trigger_event, watched_fields, conditions_ast,
                recheck_after_delay, abort_on_stage_exit, reentry_policy, delay_spec,
                actions_spec, max_ai_credits_per_run, daily_ai_credit_cap,
                failure_threshold, consecutive_failures, status, installed_by_app_id,
                blueprint_hash, created_by_user_id
            ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?, ?, ?::uuid, ?::uuid,
                ?, ?, ?, ?::text[], ?::jsonb,
                ?, ?, ?, ?::jsonb,
                ?::jsonb, ?, ?,
                ?, ?, ?, ?::uuid,
                ?, ?::uuid
            )
            ON CONFLICT (id) DO UPDATE SET
                name = EXCLUDED.name,
                priority = EXCLUDED.priority,
                conditions_ast = EXCLUDED.conditions_ast,
                recheck_after_delay = EXCLUDED.recheck_after_delay,
                abort_on_stage_exit = EXCLUDED.abort_on_stage_exit,
                actions_spec = EXCLUDED.actions_spec,
                consecutive_failures = EXCLUDED.consecutive_failures,
                status = EXCLUDED.status,
                updated_at = pg_catalog.clock_timestamp()
            SQL,
            [
                $rule->id,
                $rule->accountId,
                $rule->companyId,
                $rule->name,
                $rule->entityType,
                $rule->boardId,
                $rule->stageId,
                $rule->priority,
                $rule->ruleKind->value,
                $rule->triggerEvent,
                $pgWatchedFields,
                json_encode($rule->conditionsAst, JSON_THROW_ON_ERROR),
                $rule->recheckAfterDelay,
                $rule->abortOnStageExit,
                $rule->reentryPolicy,
                json_encode($rule->delaySpec, JSON_THROW_ON_ERROR),
                json_encode($rule->actionsSpec, JSON_THROW_ON_ERROR),
                $rule->maxAiCreditsPerRun,
                $rule->dailyAiCreditCap,
                $rule->failureThreshold,
                $rule->consecutiveFailures,
                $rule->status,
                $rule->installedByAppId,
                $rule->blueprintHash,
                $rule->createdByUserId,
            ],
        ));

        return $rule;
    }

    /**
     * @param array<string, mixed> $d
     */
    private function hydrate(array $d): AutomationRule
    {
        $watchedRaw = $d['watched_fields'] ?? [];
        $watched = is_array($watchedRaw)
            ? array_values(array_map('strval', $watchedRaw))
            : (is_string($watchedRaw) && $watchedRaw !== '{}' ? explode(',', trim($watchedRaw, '{}')) : []);

        $ast = is_string($d['conditions_ast'] ?? null)
            ? (json_decode($d['conditions_ast'], true) ?: ['op' => 'always_true'])
            : (is_array($d['conditions_ast'] ?? null) ? $d['conditions_ast'] : ['op' => 'always_true']);
        $delay = is_string($d['delay_spec'] ?? null)
            ? (json_decode($d['delay_spec'], true) ?: ['mode' => 'immediate'])
            : (is_array($d['delay_spec'] ?? null) ? $d['delay_spec'] : ['mode' => 'immediate']);
        $actions = is_string($d['actions_spec'] ?? null)
            ? (json_decode($d['actions_spec'], true) ?: [])
            : (is_array($d['actions_spec'] ?? null) ? $d['actions_spec'] : []);

        return new AutomationRule(
            id: (string) ($d['id'] ?? ''),
            accountId: (string) ($d['account_id'] ?? ''),
            companyId: (string) ($d['company_id'] ?? ''),
            name: (string) ($d['name'] ?? ''),
            entityType: (string) ($d['entity_type'] ?? ''),
            boardId: isset($d['board_id']) && is_string($d['board_id']) ? $d['board_id'] : null,
            stageId: isset($d['stage_id']) && is_string($d['stage_id']) ? $d['stage_id'] : null,
            priority: (int) ($d['priority'] ?? 100),
            ruleKind: AutomationRuleKind::from((string) ($d['rule_kind'] ?? 'stage_robots')),
            triggerEvent: (string) ($d['trigger_event'] ?? 'stage_entered'),
            watchedFields: $watched,
            conditionsAst: $ast,
            recheckAfterDelay: (bool) ($d['recheck_after_delay'] ?? true),
            abortOnStageExit: (bool) ($d['abort_on_stage_exit'] ?? true),
            reentryPolicy: (string) ($d['reentry_policy'] ?? 'once_per_correlation'),
            delaySpec: $delay,
            actionsSpec: $actions,
            maxAiCreditsPerRun: (int) ($d['max_ai_credits_per_run'] ?? 0),
            dailyAiCreditCap: (int) ($d['daily_ai_credit_cap'] ?? 0),
            failureThreshold: (int) ($d['failure_threshold'] ?? 10),
            consecutiveFailures: (int) ($d['consecutive_failures'] ?? 0),
            status: (string) ($d['status'] ?? 'active'),
            installedByAppId: isset($d['installed_by_app_id']) && is_string($d['installed_by_app_id']) ? $d['installed_by_app_id'] : null,
            blueprintHash: isset($d['blueprint_hash']) && is_string($d['blueprint_hash']) ? $d['blueprint_hash'] : null,
            createdByUserId: isset($d['created_by_user_id']) && is_string($d['created_by_user_id']) ? $d['created_by_user_id'] : null,
        );
    }
}
