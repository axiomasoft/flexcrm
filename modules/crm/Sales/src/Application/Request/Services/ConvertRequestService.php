<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Request\Services;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Entitlements\LocalEntityCapPort;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Jcs\JcsDigest;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Sales\Application\Lead\Ports\LeadModeRepository;
use FlexCrm\Modules\Sales\Application\Request\Ports\ConversionRepository;
use FlexCrm\Modules\Sales\Application\Stage\Ports\SalesEventPublisher;
use FlexCrm\Modules\Sales\Application\Stage\Ports\SalesRecordRepository;
use FlexCrm\Modules\Sales\Application\Stage\Services\StageTransitioner;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Contracts\IdempotencyRepository;
use FlexCrm\Modules\Sales\Domain\Stage\SalesEntity;
use LogicException;

final readonly class ConvertRequestService
{
    public function __construct(
        private ScopedDatabasePort $database,
        private AccessPipeline $access,
        private LocalEntityCapPort $quotas,
        private LeadModeRepository $leadMode,
        private SalesRecordRepository $records,
        private ConversionRepository $conversion,
        private StageTransitioner $stages,
        private IdempotencyRepository $idempotency,
        private SalesEventPublisher $events,
        private PrepareConversionCounterparties $counterparties,
        private JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
    ) {}

    /** @return array{entity_type: string, entity_id: string, source_version: int} */
    public function convert(string $id, string $key, string $json, SalesEntity $source = SalesEntity::Request): array
    {
        if ($this->database->isActive() || !in_array($source, [SalesEntity::Request, SalesEntity::Lead], true)) {
            throw new LogicException('Conversion must begin with a request or lead outside the tenant transaction.');
        }
        $id = strtolower($id);
        if (preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/', $id) !== 1) {
            throw SalesProblems::invalidInput();
        }
        $input = ConversionInput::parse($key, $json, $this->canonicalizer);
        $hash = JcsDigest::ofCanonical('{"id":'.json_encode($id, JSON_THROW_ON_ERROR).',"input":'.$input->canonical.'}')->value;
        [$snapshot, $target, $targetStage, $targetFacts] = $this->database->run(function () use ($source, $id, $input): array {
            $record = $this->records->find($source, $id);
            $target = $source === SalesEntity::Request && $this->leadMode->enabled() ? SalesEntity::Lead : SalesEntity::Deal;
            $stage = $this->records->initialStage($target, $input->pipelineId);

            return [$record, $target, $stage, [
                'company_id' => $record['company_id'], 'owner_id' => $record['owner_id'] ?? $this->database->scope()->actorId,
                'department_id' => $record['owner_department_id'], 'pipeline_id' => $stage['pipeline_id'], 'stage' => $stage['code'],
            ]];
        });
        $viaLead = $target === SalesEntity::Lead;
        $facts = StageTransitioner::facts($snapshot);
        $edit = $this->access->prepare('crm.'.$source->value.'.edit', [], input: [], resource: $facts);
        $targetInput = $input->writableFields();
        $dealCreate = $this->access->prepare('crm.deal.create', array_keys($targetInput), input: $targetInput, resource: $viaLead ? null : $targetFacts);
        $create = $viaLead ? $this->access->prepare('crm.lead.create', array_keys($targetInput), input: $targetInput, resource: $targetFacts) : $dealCreate;
        $cap = $viaLead ? null : $this->quotas->prepare($edit->accountId, 'crm.deal.create', 'crm.deals.max', $dealCreate->policyEpoch);
        $resolveCards = $this->counterparties->prepare($input->cards($snapshot, $source));
        $command = 'crm.'.$source->value.'.convert';
        $quotaContended = false;
        $deadline = hrtime(true) + 500_000_000;
        $work = function () use ($edit, $source, $target, $targetStage, $id, $key, $hash, $command, $snapshot, $input, $cap, $resolveCards, $viaLead, &$quotaContended): array {
            $this->conversion->acquireLock($source === SalesEntity::Request ? 'convert_req' : 'convert_lead', $id);
            $company = $edit->companyId;
            $this->conversion->acquireLock('crm_idempotency', $company.':'.$command.':'.$key);
            $replay = $this->idempotency->begin($company, $command, $key, $hash);
            if ($replay !== null) {
                return $replay['payload'];
            }
            $record = $this->records->find($source, $id, lock: true);
            if ($record['status'] === 'converted') {
                throw SalesProblems::fromCode($source->value.'_already_converted', 409, 'The record has already been converted.');
            }
            if (!in_array('converted', $source->transitions()[$record['status']] ?? [], true)) {
                throw SalesProblems::fromCode('invalid_stage_transition', 409, 'The record cannot be converted from its current status.');
            }
            if ((int) $record['version'] !== $input->version || StageTransitioner::facts($record) !== StageTransitioner::facts($snapshot)) {
                throw SalesProblems::fromCode('stale_version', 409, 'The CRM record changed. Refresh and retry.');
            }
            if ($source === SalesEntity::Request && $this->leadMode->enabled(lock: true) !== $viaLead) {
                throw SalesProblems::fromCode('lead_mode_changed', 409, 'Lead mode changed. Retry the conversion.', true);
            }
            try {
                $cap?->assertAndIncrement($company, 'crm.deals.max');
            } catch (WireError $error) {
                $quotaContended = $error->errorCode === 'command_in_progress';
                throw $error;
            }
            $cards = $resolveCards();
            if ($cards['company'] !== null && $cards['contact'] !== null) {
                $this->conversion->linkContact($company, $cards['company'], $cards['contact']);
            }
            $new = $this->stages->initialize(
                $target, $input->pipelineId, $input->targetFields($source, $record, $cards, $edit->actorId, $target), $targetStage,
            );
            if ($target === SalesEntity::Deal && $cards['contact'] !== null) {
                $this->conversion->linkDealContact($company, $new['id'], $cards['contact']);
            }

            $changes = ['converted_by' => $edit->actorId, 'converted_'.$target->value.'_id' => $new['id']];
            if ($source === SalesEntity::Request) {
                $changes += ['converted_company_id' => $cards['company'], 'converted_contact_id' => $cards['contact']];
            }
            $converted = $this->stages->convert($source, $record, $changes);
            $receipt = ['entity_type' => $target->value, 'entity_id' => $new['id'], 'source_version' => (int) $converted['version']];
            $this->events->publish('crm.'.$source->value.'.converted', $source->value, $id, $receipt['source_version'],
                ['converted_entity_type' => $target->value, 'converted_entity_id' => $new['id']]);
            $this->idempotency->complete($company, $command, $key, 200, $receipt);

            return $receipt;
        };

        do {
            $quotaContended = false;
            try {
                return $this->access->execute($edit, fn (): array => $this->access->execute($dealCreate,
                    fn (): array => $viaLead ? $this->access->execute($create, $work) : $work()));
            } catch (WireError|DomainProblem $error) {
                if (!$quotaContended || hrtime(true) >= $deadline) {
                    throw $error;
                }
                usleep(2000);
            }
        } while (true);
    }
}
