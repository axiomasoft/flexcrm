<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Stage\Actions;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Sales\Application\Stage\Ports\SalesRecordRepository;
use FlexCrm\Modules\Sales\Application\Stage\Services\SalesRecordFields;
use FlexCrm\Modules\Sales\Application\Stage\Services\StageTransitioner;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Domain\Stage\SalesEntity;

final readonly class ReadSalesRecordAction
{
    public function __construct(
        private AccessPipeline $access,
        private FieldPolicyEnforcer $fields,
        private ScopedDatabasePort $database,
        private SalesRecordRepository $records,
    ) {}

    /** @return array<string, mixed> */
    public function execute(SalesEntity $entity, string $id): array
    {
        $snapshot = $this->database->run(fn (): array => $this->records->findVisible($entity, $id));
        return $this->read($entity, $snapshot);
    }

    /** @return list<array<string, mixed>> */
    public function page(SalesEntity $entity, ?string $after): array
    {
        $permission = 'crm.'.$entity->value.'.view';
        $fields = SalesRecordFields::readable($entity);
        $auth = $this->access->prepare($permission, $fields, collection: true);
        $records = $this->access->execute($auth, fn (): array => $this->records->page($entity, $after));
        $pending = [];
        foreach ($records as $record) {
            try {
                $facts = StageTransitioner::facts($record);
                $pending[] = [$record, $facts, $this->access->prepare($permission, $fields, resource: $facts)];
            } catch (WireError|DomainProblem $error) {
                if (!self::hidden($error)) {
                    throw $error;
                }
            }
        }
        if ($pending === []) {
            return [];
        }

        $ids = array_map(static fn (array $item): string => (string) $item[0]['id'], $pending);
        $fresh = $this->access->execute($auth, fn (): array => $this->records->findVisibleByIds($entity, $ids));
        $visible = [];
        foreach ($pending as [$snapshot, $facts, $rowAuth]) {
            try {
                $record = $this->access->execute($rowAuth, function () use ($fresh, $snapshot, $facts): array {
                    $current = $fresh[(string) $snapshot['id']] ?? throw SalesProblems::fromCode('resource_not_found', 404, 'The CRM record is unavailable.');
                    if (StageTransitioner::facts($current) !== $facts) {
                        throw SalesProblems::fromCode('authorization_changed', 409, 'The CRM record changed. Refresh and retry.');
                    }

                    return $current;
                });
                $visible[] = $this->fields->projectRead($rowAuth->fields, SalesRecordFields::project($entity, $record));
            } catch (WireError|DomainProblem $error) {
                if (!self::hidden($error)) {
                    throw $error;
                }
            }
        }

        return $visible;
    }

    /** @param array<string, mixed> $snapshot @return array<string, mixed> */
    private function read(SalesEntity $entity, array $snapshot): array
    {
        $id = $snapshot['id'];
        $facts = StageTransitioner::facts($snapshot);
        $auth = $this->access->prepare('crm.'.$entity->value.'.view', SalesRecordFields::readable($entity), resource: $facts);
        $sourceFacts = null;
        $sourceAdmission = false;
        if ($entity === SalesEntity::Request && isset($snapshot['conversation_id'])
            && is_string($snapshot['conversation_id']) && $snapshot['conversation_id'] !== '') {
            $source = $this->database->run(fn (): ?object => $this->database->connection()->table($this->conversationsTable())
                ->useWritePdo()->where('company_id', $auth->companyId)->where('id', $snapshot['conversation_id'])
                ->first(['company_id', 'assigned_user_id', 'queue_department_id']));
            if ($source !== null) {
                $sourceFacts = [
                    'company_id' => (string) $source->company_id,
                    'owner_id' => $source->assigned_user_id !== null ? (string) $source->assigned_user_id : null,
                    'department_id' => $source->queue_department_id !== null ? (string) $source->queue_department_id : null,
                ];
                try {
                    $this->access->prepare('crm.conversation.edit', [], resource: $sourceFacts);
                    $sourceAdmission = true;
                } catch (WireError|DomainProblem $error) {
                    if (!self::hidden($error)) {
                        throw $error;
                    }
                }
            }
        }

        [$record, $sourceRef, $stageHistory] = $this->access->execute($auth, function () use ($auth, $entity, $id, $facts, $sourceFacts, $sourceAdmission): array {
            $record = $this->records->findVisible($entity, $id);
            if (StageTransitioner::facts($record) !== $facts) {
                throw SalesProblems::fromCode('authorization_changed', 409, 'The CRM record changed. Refresh and retry.');
            }
            $sourceRef = null;
            if ($entity === SalesEntity::Request && $sourceAdmission && $sourceFacts !== null
                && isset($record['conversation_id']) && is_string($record['conversation_id'])
                && $record['conversation_id'] !== '') {
                $visible = $this->database->connection()->table($this->conversationsTable())->useWritePdo()
                    ->where('company_id', $auth->companyId)->where('id', $record['conversation_id'])
                    ->first(['company_id', 'assigned_user_id', 'queue_department_id']);
                if ($visible !== null
                    && (string) $visible->company_id === $sourceFacts['company_id']
                    && ($visible->assigned_user_id !== null ? (string) $visible->assigned_user_id : null) === $sourceFacts['owner_id']
                    && ($visible->queue_department_id !== null ? (string) $visible->queue_department_id : null) === $sourceFacts['department_id']) {
                    $sourceRef = ['type' => 'conversation', 'id' => $record['conversation_id']];
                }
            }
            $stageHistory = null;
            if ($entity === SalesEntity::Deal) {
                $historyTable = $this->stageHistoryTable();
                $stageHistory = $this->database->connection()->table($historyTable)->useWritePdo()
                    ->where('company_id', $auth->companyId)
                    ->where('entity_type', 'deal')
                    ->where('entity_id', $id)
                    ->orderBy('visit_seq', 'desc')
                    ->orderBy('id', 'desc')
                    ->limit(50)
                    ->get(['id', 'from_stage_id', 'to_stage_id', 'transition_kind', 'visit_seq', 'entered_at', 'exited_at'])
                    ->map(static fn (object $row): array => [
                        'id' => (string) $row->id,
                        'from_stage_id' => $row->from_stage_id !== null ? (string) $row->from_stage_id : null,
                        'to_stage_id' => (string) $row->to_stage_id,
                        'transition_kind' => (string) $row->transition_kind,
                        'visit_seq' => (int) $row->visit_seq,
                        'entered_at' => (string) $row->entered_at,
                        'exited_at' => $row->exited_at !== null ? (string) $row->exited_at : null,
                    ])
                    ->all();
            }

            return [$record, $sourceRef, $stageHistory];
        });

        $projected = $this->fields->projectRead($auth->fields, SalesRecordFields::project($entity, $record));
        if ($entity === SalesEntity::Request) {
            $projected['sourceRef'] = $sourceRef;
        } elseif ($entity === SalesEntity::Deal) {
            $projected['stage_history'] = $stageHistory ?? [];
        }

        return $projected;
    }

    private static function hidden(WireError|DomainProblem $error): bool
    {
        $code = $error instanceof DomainProblem ? ($error->legacyV1Code() ?? $error->errorCode) : $error->errorCode;

        return in_array($code, ['authorization_denied', 'resource_not_found'], true);
    }

    private function conversationsTable(): string
    {
        $hasV2 = (bool) $this->database->connection()->scalar("SELECT pg_catalog.to_regclass('sales.stages') IS NOT NULL", [], false);

        return $hasV2 ? 'sales.conversations' : 'crm.crm_conversations';
    }

    private function stageHistoryTable(): string
    {
        $hasV2 = (bool) $this->database->connection()->scalar("SELECT pg_catalog.to_regclass('sales.stages') IS NOT NULL", [], false);

        return $hasV2 ? 'sales.stage_history' : 'crm.crm_stage_history';
    }
}
