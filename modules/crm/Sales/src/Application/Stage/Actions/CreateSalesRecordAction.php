<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Stage\Actions;

use Closure;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Entitlements\LocalEntityCapPort;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Sales\Application\Lead\Ports\LeadModeRepository;
use FlexCrm\Modules\Sales\Application\Request\Ports\ConversionRepository;
use FlexCrm\Modules\Sales\Application\Stage\Ports\SalesRecordRepository;
use FlexCrm\Modules\Sales\Application\Stage\Services\SalesRecordFields;
use FlexCrm\Modules\Sales\Application\Stage\Services\StageTransitioner;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Contracts\IdempotencyRepository;
use FlexCrm\Modules\Sales\Domain\Stage\SalesEntity;

final readonly class CreateSalesRecordAction
{
    public function __construct(
        private AccessPipeline $access,
        private FieldPolicyEnforcer $fields,
        private LeadModeRepository $leadMode,
        private LocalEntityCapPort $quotas,
        private ConversionRepository $locks,
        private IdempotencyRepository $idempotency,
        private StageTransitioner $stages,
        private ScopedDatabasePort $database,
        private SalesRecordRepository $records,
    ) {}

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function execute(SalesEntity $entity, array $input, string $key, string $hash, ?Closure $beforeCreate = null): array
    {
        $command = 'crm.'.$entity->value.'.create';
        $pipeline = $input['pipeline_id'] ?? null;
        [$stage, $facts] = $this->database->run(function () use ($entity, $pipeline): array {
            if ($entity === SalesEntity::Lead && !$this->leadMode->enabled()) {
                return [null, null];
            }
            $stage = $this->records->initialStage($entity, $pipeline);
            $scope = $this->database->scope();

            return [$stage, ['company_id' => $scope->scopeId, 'owner_id' => $scope->actorId,
                'pipeline_id' => $stage['pipeline_id'], 'stage' => $stage['code']]];
        });
        $auth = $this->access->prepare($command, SalesRecordFields::readable($entity), input: $input, resource: $facts);
        $cap = $entity === SalesEntity::Deal ? $this->quotas->prepare($auth->accountId, $command, 'crm.deals.max', $auth->policyEpoch) : null;

        $result = $this->access->execute($auth, function () use ($auth, $entity, $input, $cap, $key, $hash, $command, $stage, $pipeline, $beforeCreate): array {
            $this->locks->acquireLock('crm_idempotency', $auth->companyId.':'.$command.':'.$key);
            $replay = $this->idempotency->begin($auth->companyId, $command, $key, $hash);
            if ($replay !== null) {
                return $replay['payload']['record'];
            }
            if ($entity === SalesEntity::Lead && !$this->leadMode->enabled(lock: true)) {
                throw SalesProblems::fromCode('lead_mode_disabled', 409, 'Lead mode is disabled.');
            }
            if ($stage === null) {
                throw SalesProblems::fromCode('lead_mode_changed', 409, 'Lead mode changed. Retry lead creation.', true);
            }
            $cap?->assertAndIncrement($auth->companyId, 'crm.deals.max');
            unset($input['pipeline_id']);
            $input['owner_id'] = $auth->actorId;
            if ($beforeCreate !== null) {
                $input += $beforeCreate();
            }
            $record = SalesRecordFields::project($entity, $this->stages->initialize($entity, $pipeline, $input, $stage));
            $this->idempotency->complete($auth->companyId, $command, $key, 201, ['record' => $record]);

            return $record;
        });

        return $this->fields->projectRead($auth->fields, $result);
    }
}
