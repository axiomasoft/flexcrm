<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Stage\Services;

use FlexChassis\Kernel\Money\MoneyAmount;
use FlexCrm\Modules\Sales\Application\Stage\Ports\SalesEventPublisher;
use FlexCrm\Modules\Sales\Application\Stage\Ports\SalesRecordRepository;
use FlexCrm\Modules\Sales\Application\Stage\Ports\SalesStateMachine;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Domain\Stage\SalesEntity;
use FlexCrm\Modules\Sales\Domain\Stage\StageTransitionRules;
use InvalidArgumentException;

final readonly class StageTransitioner
{
    public function __construct(
        private SalesRecordRepository $records,
        private SalesStateMachine $machine,
        private StageTransitionRules $rules,
        private SalesEventPublisher $events,
    ) {}

    /** @param array<string, mixed> $fields @param array<string, mixed>|null $authorizedStage @return array<string, mixed> */
    public function initialize(SalesEntity $entity, ?string $pipelineId, array $fields, ?array $authorizedStage = null): array
    {
        $stage = $this->records->initialStage($entity, $pipelineId);
        if ($authorizedStage !== null && ($stage['id'] !== $authorizedStage['id'] || $stage['code'] !== $authorizedStage['code'])) {
            throw SalesProblems::fromCode('authorization_changed', 409, 'The initial stage changed. Refresh and retry.', true);
        }
        $state = $entity->initialState();
        $initial = [
            'pipeline_id' => $stage['pipeline_id'], 'stage_id' => $stage['id'], 'status' => $state,
        ];
        if ($entity === SalesEntity::Deal) {
            $initial += [
                'win_probability' => $stage['win_probability'],
                'forecast_category' => $stage['default_forecast_category'],
            ];
        }
        $initial += $fields + ['currency' => $stage['default_currency']];
        try {
            MoneyAmount::scaleForCurrency($initial['currency']);
        } catch (InvalidArgumentException) {
            throw SalesProblems::invalidInput();
        }
        if ($entity === SalesEntity::Deal) {
            $amount = $initial['amount_minor'] ?? 0;
            $initial += ['subtotal_minor' => $amount, 'amount_base_minor' => $amount, 'base_currency' => $initial['currency']];
        }
        $this->rules->checkRequiredFields($initial, $stage);
        $record = $this->machine->fire($entity, 'initial', $state, fn (): array => $this->records->insert($entity, $initial));
        $this->records->appendHistory($entity, null, $record, 'initial', null);
        $this->events->publish('crm.'.$entity->value.'.created', $entity->value, $record['id'], (int) $record['version'],
            ['stage_id' => $record['stage_id'], 'owner_id' => $record['owner_id']]);

        return $record;
    }

    /** @param array<string, mixed> $snapshot @return array<string, mixed> */
    public function move(
        SalesEntity $entity,
        array $snapshot,
        string $targetStageId,
        int $version,
        ?string $status,
        ?string $reason,
        ?string $reasonId,
        bool $reopenAuthorized,
        ?string $authorizedTargetCode = null,
    ): array {
        $record = $this->lockVersion($entity, $snapshot, $version);
        $from = $this->records->stage($entity, $record['stage_id']);
        $to = $this->records->stage($entity, $targetStageId);
        if ($authorizedTargetCode !== null && $to['code'] !== $authorizedTargetCode) {
            throw SalesProblems::fromCode('authorization_changed', 409, 'The destination stage changed. Refresh and retry.');
        }
        $status = $this->targetStatus($entity, $record, $to, $status);
        if ($reasonId !== null) {
            $this->records->assertReason($entity, $reasonId);
        }
        $changes = $entity === SalesEntity::Deal
            ? $this->rules->dealChanges($record, $to, $reason, $reasonId, $reopenAuthorized)
            : match ($status) {
                'rejected' => ['reject_reason_id' => $reasonId],
                'junk' => ['junk_reason_id' => $reasonId],
                default => [],
            };
        if ($record['stage_id'] === $targetStageId && $record['status'] === $status) {
            return $record;
        }
        $this->rules->checkTopology($from, $to, $record['stage_id'] === $targetStageId
            || ($from['transition_mode'] === 'sequential_forward' && $this->records->isNextOpenStage($from, $to)));
        $this->rules->checkRequiredFields($changes + $record, $to);

        $kind = match (true) {
            $status === 'won' => 'close_won',
            $status === 'lost' => 'close_lost',
            $entity === SalesEntity::Deal && $record['status'] !== 'open' => 'reopen',
            default => 'stage_move',
        };
        $current = $this->apply($entity, $record, $status, ['stage_id' => $targetStageId] + $changes, $kind, $reason);
        $event = match (true) {
            $entity !== SalesEntity::Deal => 'updated',
            in_array($status, ['won', 'lost'], true) => $status,
            default => 'stage_changed',
        };
        $this->events->publish('crm.'.$entity->value.'.'.$event, $entity->value, $current['id'], (int) $current['version'],
            ['from_stage_id' => $record['stage_id'], 'stage_id' => $targetStageId, 'status' => $status]);

        return $current;
    }

    /** @param array<string, mixed> $snapshot @return array<string, mixed> */
    public function lockVersion(SalesEntity $entity, array $snapshot, int $version): array
    {
        $record = $this->records->find($entity, $snapshot['id'], lock: true);
        if ((int) $record['version'] !== $version || self::facts($record) !== self::facts($snapshot)) {
            throw SalesProblems::fromCode('stale_version', 409, 'The CRM record changed. Refresh and retry.');
        }

        return $record;
    }

    /** @param array<string, mixed> $locked @param array<string, mixed> $conversion @return array<string, mixed> */
    public function convert(SalesEntity $entity, array $locked, array $conversion): array
    {
        return $this->apply($entity, $locked, 'converted', $conversion, 'convert', null);
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    public static function facts(array $row): array
    {
        return [
            'company_id' => $row['company_id'], 'owner_id' => $row['owner_id'],
            'department_id' => $row['owner_department_id'],
            'pipeline_id' => $row['pipeline_id'], 'stage' => $row['stage_code'] ?? $row['stage_id'], 'stage_id' => $row['stage_id'],
        ];
    }

    /** @param array<string, mixed> $record @param array<string, mixed> $stage */
    private function targetStatus(SalesEntity $entity, array $record, array $stage, ?string $requested): string
    {
        if ($entity === SalesEntity::Deal) {
            if ($requested !== null && $requested !== $stage['semantics']) {
                throw SalesProblems::fromCode('invalid_stage_transition', 409, 'Deal status must match destination stage semantics.');
            }

            return $stage['semantics'];
        }
        if ($requested === 'converted') {
            throw SalesProblems::fromCode('invalid_stage_transition', 409, 'Conversion requires the convert command.');
        }

        return $requested ?? $record['status'];
    }

    /** @param array<string, mixed> $record @param array<string, mixed> $changes @return array<string, mixed> */
    private function apply(SalesEntity $entity, array $record, string $status, array $changes, string $kind, ?string $reason): array
    {
        $current = $this->machine->fire($entity, $record['status'], $status, fn (): array =>
            $this->records->updateStage($entity, $record['id'], ['status' => $status] + $changes));
        $this->records->appendHistory($entity, $record, $current, $kind, $reason);

        return $current;
    }
}
