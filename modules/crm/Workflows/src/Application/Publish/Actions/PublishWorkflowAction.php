<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Publish\Actions;

use FlexCrm\Modules\Workflows\Application\Approval\ApproverDirectory;
use FlexCrm\Modules\Workflows\Application\Runtime\Services\WorkflowAccess;
use FlexCrm\Modules\Workflows\Application\Runtime\WorkflowEvents;
use FlexCrm\Modules\Workflows\Application\Runtime\WorkflowRepository;
use FlexCrm\Modules\Workflows\Contracts\SmartProcessVerticalRegistry;
use FlexCrm\Modules\Workflows\Domain\Approval\ApprovalSpec;
use FlexCrm\Modules\Workflows\Domain\Graph\GraphValidator;
use FlexCrm\Modules\Workflows\Domain\Runtime\WorkflowActor;
use FlexCrm\Modules\Workflows\Domain\Runtime\WorkflowFingerprint;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Modules\Workflows\Domain\Runtime\WorkflowRecord as Record;
use Illuminate\Database\ConnectionInterface;

final readonly class PublishWorkflowAction
{
    public function __construct(
        private WorkflowAccess $access,
        private WorkflowRepository $store,
        private GraphValidator $validator,
        private SmartProcessVerticalRegistry $registry,
        private ApproverDirectory $directory,
        private WorkflowFingerprint $fingerprint,
        private WorkflowEvents $events,
    ) {}

    public function execute(string $definitionId, int $revision): array
    {
        $auth = $this->access->prepare('proc.definition.publish', ['revision' => $revision]);
        $this->access->requireCompanyScope($auth);

        return $this->access->run($auth, function (ConnectionInterface $db, WorkflowActor $actor) use ($definitionId, $revision): array {
            $company = $actor->companyId;
            $definition = $this->store->find($db, Record::Definition, $company, ['id' => $definitionId], true)
                ?? throw WorkflowsProblems::fromCode('WFL_DEFINITION_NOT_FOUND', 404);
            $draft = $this->store->find($db, Record::Draft, $company, ['definition_id' => $definitionId], true)
                ?? throw WorkflowsProblems::fromCode('WFL_DRAFT_NOT_FOUND', 404);
            if ($draft->last_editor === $actor->actorId) {
                throw WorkflowsProblems::fromCode('WFL_PUBLISH_SOD', 403);
            }
            if ((int) $draft->revision !== $revision || $draft->published_version_id !== null) {
                throw WorkflowsProblems::fromCode('WFL_DRAFT_REVISION_CONFLICT', 409);
            }
            $variables = $this->registry->expressionVariables($definition->kind);
            $document = json_decode($draft->graph_json, true, flags: JSON_THROW_ON_ERROR);
            if (isset($document['field_schema_id'])) {
                if (!ApprovalSpec::uuid($document['field_schema_id'])) {
                    throw WorkflowsProblems::fromCode('WFL_GRAPH_INVALID_FIELD_SCHEMA');
                }
                $variables += $this->store->subjectFieldTypes($db, $company, $document['field_schema_id']);
            }
            $trigger = json_decode($draft->trigger_config, true, flags: JSON_THROW_ON_ERROR);
            $document = isset($trigger['filter']) ? ['filter' => $trigger['filter']] + $document : $document;
            $graph = $this->validator->validate($document, $variables,
                fn (string $role): bool => $this->directory->roleExists($db, $company, $role),
                $this->registry->actions($definition->kind));
            $hash = $this->fingerprint->digest($graph->document);
            $digest = $this->fingerprint->digest(['graph_hash' => $hash, 'validator' => 1]);
            $current = $definition->current_published_version_id;
            $number = 1;
            if ($current !== null) {
                $old = $this->store->find($db, Record::Version, $company, ['id' => $current], true)
                    ?? throw WorkflowsProblems::fromCode('WFL_VERSION_NOT_FOUND', 409);
                $number = (int) $old->version_no + 1;
                $this->store->update($db, Record::Version, $company, $current, ['status' => 'retired']);
            }
            $version = $this->store->insert($db, Record::Version, $company, [
                'definition_id' => $definitionId, 'version_no' => $number, 'status' => 'published',
                'engine' => 'db_dag', 'graph_json' => $this->fingerprint->encode($graph->document),
                'graph_hash' => $hash, 'validation_digest' => $digest, 'published_by' => $actor->actorId,
                'published_at' => gmdate('c'), 'max_rework_rounds' => $document['max_rework_rounds'] ?? 10,
            ]);
            $this->store->update($db, Record::Definition, $company, $definitionId, [
                'current_published_version_id' => $version->id, 'trigger_event' => $trigger['event'] ?? null,
                'trigger_entity_scope_id' => $trigger['entity_scope_id'] ?? null,
                'trigger_filter_ast' => isset($trigger['filter']) ? $this->fingerprint->encode($trigger['filter']) : null,
            ]);
            $this->store->update($db, Record::Draft, $company, $draft->id, [
                'published_version_id' => $version->id, 'last_validation' => $this->fingerprint->encode(['digest' => $digest]),
            ]);
            $receipt = ['id' => $version->id, 'definition_id' => $definitionId, 'version_no' => $number, 'graph_hash' => $hash];
            $this->events->emit($db, $actor, 'proc.version.published', 'proc:def:'.$definitionId, $number, $receipt);

            return $receipt;
        });
    }
}
