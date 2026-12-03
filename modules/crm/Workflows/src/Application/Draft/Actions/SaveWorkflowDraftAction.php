<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Draft\Actions;

use FlexCrm\Modules\Workflows\Application\Runtime\Services\WorkflowAccess;
use FlexCrm\Modules\Workflows\Application\Runtime\WorkflowEvents;
use FlexCrm\Modules\Workflows\Application\Runtime\WorkflowRepository;
use FlexCrm\Modules\Workflows\Domain\Approval\ApprovalSpec;
use FlexCrm\Modules\Workflows\Domain\Graph\GraphValidator;
use FlexCrm\Modules\Workflows\Domain\Runtime\WorkflowActor;
use FlexCrm\Modules\Workflows\Domain\Runtime\WorkflowFingerprint;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Modules\Workflows\Domain\Runtime\WorkflowRecord as Record;
use Illuminate\Database\ConnectionInterface;

final readonly class SaveWorkflowDraftAction
{
    public function __construct(private WorkflowAccess $access, private WorkflowRepository $store,
        private WorkflowFingerprint $fingerprint, private WorkflowEvents $events) {}

    public function studio(string $definitionId, int $revision, array $graph, array $trigger = []): array
    {
        return $this->save($definitionId, $revision, 'studio_ui', $graph, $trigger);
    }

    public function fromPrompt(string $definitionId, int $revision, array $graph, array $trigger = []): array
    {
        return $this->save($definitionId, $revision, 'ai_prompt', $graph, $trigger);
    }

    public function install(string $templateId, string $definitionId, int $revision): array
    {
        return $this->save($definitionId, $revision, 'template_install', [], [], $templateId);
    }

    private function save(string $definitionId, int $revision, string $origin, array $graph, array $trigger, ?string $templateId = null): array
    {
        $input = $templateId === null ? ['revision' => $revision, 'graph' => $graph, 'trigger' => $trigger]
            : ['revision' => $revision, 'template_id' => $templateId];
        $auth = $this->access->prepare('proc.definition.edit', $input);
        $this->access->requireCompanyScope($auth);

        return $this->access->run($auth, function (ConnectionInterface $db, WorkflowActor $actor) use ($definitionId, $revision, $origin, $graph, $trigger, $templateId): array {
            $company = $actor->companyId;
            $definition = $this->store->find($db, Record::Definition, $company, ['id' => $definitionId], true)
                ?? throw WorkflowsProblems::fromCode('WFL_DEFINITION_NOT_FOUND', 404);
            if ($templateId !== null) {
                $template = $this->store->find($db, Record::Template, $company, ['id' => $templateId])
                    ?? throw WorkflowsProblems::fromCode('WFL_TEMPLATE_NOT_FOUND', 404);
                if ($template->kind !== $definition->kind) {
                    throw WorkflowsProblems::fromCode('WFL_TEMPLATE_KIND_MISMATCH');
                }
                $blueprint = json_decode($template->blueprint_json, true, flags: JSON_THROW_ON_ERROR);
                $graph = $blueprint['graph'] ?? $blueprint;
                $trigger = $blueprint['trigger'] ?? [];
            }
            $this->assertTrigger($trigger);
            $existing = $this->store->find($db, Record::Draft, $company, ['definition_id' => $definitionId], true);
            if ((int) ($existing->revision ?? 0) !== $revision) {
                throw WorkflowsProblems::fromCode('WFL_DRAFT_REVISION_CONFLICT', 409);
            }
            $changes = [
                'base_version_id' => $definition->current_published_version_id, 'published_version_id' => null,
                'graph_json' => $this->fingerprint->encode((object) $graph),
                'trigger_config' => $this->fingerprint->encode((object) $trigger),
                'origin' => $origin, 'last_editor' => $actor->actorId, 'last_validation' => null, 'revision' => $revision + 1,
            ];
            if (strlen($changes['graph_json']) > 262_144) {
                throw WorkflowsProblems::fromCode('wfl_graph_quota_exceeded');
            }
            if ($existing === null) {
                $existing = $this->store->insert($db, Record::Draft, $company, ['definition_id' => $definitionId] + $changes);
            } else {
                $this->store->update($db, Record::Draft, $company, $existing->id, $changes);
            }
            $receipt = ['id' => $existing->id, 'definition_id' => $definitionId, 'revision' => $revision + 1, 'origin' => $origin];
            $this->events->emit($db, $actor, 'proc.draft.saved', 'proc:draft:'.$existing->id, $revision + 1, $receipt);

            return $receipt;
        });
    }

    private function assertTrigger(array $trigger): void
    {
        if (array_diff(array_keys($trigger), ['event', 'entity_scope_id', 'filter']) !== []
            || (isset($trigger['event']) && !GraphValidator::identifier($trigger['event']))
            || (isset($trigger['entity_scope_id']) && !ApprovalSpec::uuid($trigger['entity_scope_id']))
            || (isset($trigger['filter']) && !is_array($trigger['filter']))) {
            throw WorkflowsProblems::fromCode('WFL_GRAPH_INVALID_TRIGGER');
        }
    }
}
