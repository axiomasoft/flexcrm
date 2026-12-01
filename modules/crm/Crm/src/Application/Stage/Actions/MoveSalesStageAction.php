<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Crm\Application\Stage\Actions;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\AccessControl\Contracts\FieldPolicyEnforcerPort;
use FlexCrm\Modules\Crm\Application\Stage\Ports\SalesRecordRepository;
use FlexCrm\Modules\Crm\Application\Stage\Services\SalesCommandReplay;
use FlexCrm\Modules\Crm\Application\Stage\Services\SalesRecordFields;
use FlexCrm\Modules\Crm\Application\Stage\Services\StageTransitioner;
use FlexCrm\Modules\Crm\Contracts\StageTransitionPort;
use FlexCrm\Modules\Crm\Domain\Stage\SalesEntity;

final readonly class MoveSalesStageAction implements StageTransitionPort
{
    public function __construct(
        private AccessPipelinePort $access,
        private FieldPolicyEnforcerPort $projection,
        private ScopedDatabasePort $database,
        private SalesRecordRepository $records,
        private StageTransitioner $stages,
        private SalesCommandReplay $replay,
    ) {}

    public function move(
        SalesEntity $entity,
        string $id,
        string $stageId,
        int $version,
        ?string $status = null,
        ?string $reason = null,
        ?string $reasonId = null,
        ?array $command = null,
    ): array {
        [$snapshot, $target] = $this->database->run(fn (): array => [
            $this->records->find($entity, $id), $this->records->stage($entity, $stageId),
        ]);
        $facts = StageTransitioner::facts($snapshot) + ['target_stage' => $target['code']];
        $reasonField = $entity === SalesEntity::Deal ? 'lost_reason_id' : 'reason_id';
        $fields = array_filter(['stage_id' => $stageId, 'status' => $status, 'reopen_reason' => $reason, $reasonField => $reasonId],
            static fn (mixed $value): bool => $value !== null);
        $permission = $entity === SalesEntity::Deal ? 'crm.deal.move_stage' : 'crm.'.$entity->value.'.edit';
        $authorization = $this->access->prepare($permission, array_values(array_unique([...SalesRecordFields::readable($entity), ...array_keys($fields)])), input: $fields, resource: $facts);
        $reopen = $entity === SalesEntity::Deal && $target['semantics'] === 'open' && $snapshot['status'] !== 'open'
            && $snapshot['commerz_order_id'] === null
            ? $this->access->prepare('crm.deal.reopen', [], input: [], resource: $facts) : null;
        $move = fn (): array => SalesRecordFields::project($entity, $this->stages->move(
            $entity, $snapshot, $stageId, $version, $status, $reason, $reasonId, $reopen !== null, $target['code'],
        ));

        $record = $this->access->execute($authorization, fn (): array => $this->replay->execute(
            $authorization->companyId, 'crm.'.$entity->value.'.stage', $command,
            fn (): array => $reopen === null ? $move() : $this->access->execute($reopen, $move),
        ));

        return $this->projection->projectRead($authorization->fields, $record);
    }
}
