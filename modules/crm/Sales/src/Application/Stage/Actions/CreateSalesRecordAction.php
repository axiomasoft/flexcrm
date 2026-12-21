<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Stage\Actions;

use Closure;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Entitlements\LocalEntityCapPort;
use FlexChassis\Wire\WireError;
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
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\PgCampaignAttributionRepository;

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
        private ?PgCampaignAttributionRepository $campaignAttribution = null,
    ) {}

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function execute(SalesEntity $entity, array $input, string $key, string $hash, ?Closure $beforeCreate = null): array
    {
        $sourceRef = null;
        $sourceFacts = null;
        $campaignProof = null;
        if ($entity === SalesEntity::Request && array_key_exists('campaignProof', $input)) {
            $rawProof = $input['campaignProof'];
            unset($input['campaignProof']);
            if ($rawProof !== null) {
                if (!is_string($rawProof) || trim($rawProof) === '') {
                    throw SalesProblems::invalidInput('Invalid campaignProof payload.');
                }
                $campaignProof = $rawProof;
            }
        }
        if ($entity === SalesEntity::Request && array_key_exists('sourceRef', $input)) {
            $rawRef = $input['sourceRef'];
            unset($input['sourceRef']);
            if ($rawRef !== null) {
                if (!is_array($rawRef) || ($rawRef['type'] ?? null) !== 'conversation' || !is_string($rawRef['id'] ?? null)) {
                    throw SalesProblems::invalidInput('Invalid sourceRef payload.');
                }
                $sourceRef = ['type' => 'conversation', 'id' => strtolower($rawRef['id'])];
                $source = $this->database->run(fn (): ?object => $this->database->connection()
                    ->table($this->conversationsTable())->useWritePdo()
                    ->where('company_id', $this->database->scope()->scopeId)
                    ->where('id', $sourceRef['id'])
                    ->first(['company_id', 'assigned_user_id', 'queue_department_id']));
                if ($source === null) {
                    throw SalesProblems::fromCode('resource_not_found', 404, 'The source conversation is unavailable.');
                }
                $sourceFacts = [
                    'company_id' => (string) $source->company_id,
                    'owner_id' => $source->assigned_user_id !== null ? (string) $source->assigned_user_id : null,
                    'department_id' => $source->queue_department_id !== null ? (string) $source->queue_department_id : null,
                ];
                try {
                    $this->access->prepare('crm.conversation.edit', [], input: [], resource: $sourceFacts);
                } catch (WireError|DomainProblem $error) {
                    throw SalesProblems::fromCode('resource_not_found', 404, 'The source conversation is unavailable.');
                }
            }
        }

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

        $result = $this->access->execute($auth, function () use ($auth, $entity, $input, $cap, $key, $hash, $command, $stage, $pipeline, $beforeCreate, $sourceRef, $sourceFacts, $campaignProof): array {
            $this->locks->acquireLock('crm_idempotency', $auth->companyId.':'.$command.':'.$key);
            $replay = $this->idempotency->begin($auth->companyId, $command, $key, $hash);
            if ($replay !== null) {
                return [
                    'record' => $replay['payload']['record'],
                    'sourceRef' => $replay['payload']['sourceRef'] ?? null,
                ];
            }
            if ($entity === SalesEntity::Lead && !$this->leadMode->enabled(lock: true)) {
                throw SalesProblems::fromCode('lead_mode_disabled', 409, 'Lead mode is disabled.');
            }
            if ($stage === null) {
                throw SalesProblems::fromCode('lead_mode_changed', 409, 'Lead mode changed. Retry lead creation.', true);
            }
            if ($sourceRef !== null) {
                $visible = $this->database->connection()->table($this->conversationsTable())->useWritePdo()
                    ->where('company_id', $auth->companyId)
                    ->where('id', $sourceRef['id'])
                    ->first(['company_id', 'assigned_user_id', 'queue_department_id']);
                if ($visible === null || $sourceFacts === null
                    || (string) $visible->company_id !== $sourceFacts['company_id']
                    || ($visible->assigned_user_id !== null ? (string) $visible->assigned_user_id : null) !== $sourceFacts['owner_id']
                    || ($visible->queue_department_id !== null ? (string) $visible->queue_department_id : null) !== $sourceFacts['department_id']) {
                    throw SalesProblems::fromCode('resource_not_found', 404, 'The source conversation is unavailable.');
                }
                $input['conversation_id'] = $sourceRef['id'];
            }
            $cap?->assertAndIncrement($auth->companyId, 'crm.deals.max');
            unset($input['pipeline_id']);
            $input['owner_id'] = $auth->actorId;
            if ($beforeCreate !== null) {
                $input += $beforeCreate();
            }
            $initialized = $this->stages->initialize($entity, $pipeline, $input, $stage);
            if ($entity === SalesEntity::Request && $campaignProof !== null && $this->campaignAttribution !== null && isset($initialized['id'])) {
                $intakeChannel = isset($input['intake_channel']) && is_string($input['intake_channel'])
                    ? $input['intake_channel']
                    : 'web';
                $this->campaignAttribution->attachAttributionToRequest(
                    requestId: (string) $initialized['id'],
                    campaignProof: $campaignProof,
                    intakeChannel: $intakeChannel,
                );
            }
            $record = SalesRecordFields::project($entity, $initialized);
            $resolvedConversationId = isset($initialized['conversation_id']) && is_string($initialized['conversation_id'])
                ? $initialized['conversation_id']
                : null;
            $resolvedSourceRef = $resolvedConversationId !== null
                ? ['type' => 'conversation', 'id' => $resolvedConversationId]
                : null;
            $payload = ['record' => $record];
            if ($resolvedSourceRef !== null) {
                $payload['sourceRef'] = $resolvedSourceRef;
            }
            $this->idempotency->complete($auth->companyId, $command, $key, 201, $payload);

            return ['record' => $record, 'sourceRef' => $resolvedSourceRef];
        });

        $projected = $this->fields->projectRead($auth->fields, $result['record']);
        if ($entity === SalesEntity::Request && $result['sourceRef'] !== null) {
            $projected['sourceRef'] = $result['sourceRef'];
        }

        return $projected;
    }

    private function conversationsTable(): string
    {
        $hasV2 = (bool) $this->database->connection()->scalar("SELECT pg_catalog.to_regclass('sales.stages') IS NOT NULL", [], false);

        return $hasV2 ? 'sales.conversations' : 'crm.crm_conversations';
    }
}
