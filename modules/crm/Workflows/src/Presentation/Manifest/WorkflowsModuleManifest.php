<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Presentation\Manifest;

use FlexCrm\Sdk\Access\PermissionScopes;
use FlexCrm\Modules\Workflows\Application\Actions\{CancelSigningAttemptAction, CancelWorkflowExecutionAction, ConfigureOooDelegationAction, CreateAutomationRuleAction, CreateSigningEnvelopeAction, CreateWorkflowDraftAction, DecidePersonnelDraftAction, DispatchAutomationEventAction, PreparePersonnelCaseAction, ReconcileSigningAttemptAction, RegisterSigningEnvelopeAction, SavePersonnelDraftAction, SaveSigningProfileAction, SignalWorkflowExecutionAction, StartSigningAttemptAction, StartWorkflowAction, StopPersonnelBatchAction, SubmitApprovalDecisionAction, UpdateAutomationRuleAction};
use FlexCrm\Modules\Workflows\Application\Queries\{DryRunAutomationRuleQuery, ExplainAutomationRunQuery, ExportSigningRegistryQuery, GetWorkflowExecutionStatusQuery, ListAutomationRulesQuery, ListPendingApprovalsQuery, ListPersonnelCasesQuery, ListSigningProfilesQuery, ListWorkflowDefinitionsQuery, ReadPersonnelBatchQuery, ReadPersonnelCaseQuery, ReadSigningAttemptQuery, ReadSigningEnvelopeQuery, ReadSigningRegistryQuery};
use FlexCrm\Modules\Workflows\Infrastructure\Consumers\SigningEvidenceConsumer;
use Flex\Sdk\Access\{PermissionCatalogContributor, PermissionDefinition};
use Flex\Sdk\Events\ConsumerRegistration;
use FlexCrm\Sdk\CellModuleManifest;

/**
 * Declarative module manifest for `Workflows` (`flexcrm/mod-workflows`, schema `workflows.*`),
 * registering all public operations (8 MCP tools) and Outbox consumers (excluding inbound
 * financial notification signals, which must never bypass authoritative reconciliation).
 */
final readonly class WorkflowsModuleManifest implements CellModuleManifest, PermissionCatalogContributor
{
    public function moduleSlug(): string { return 'workflows'; }
    public function cellId(): string { return 'crm'; }
    public function composerPackage(): string { return 'flexcrm/mod-workflows'; }
    public function ownedSchemas(): array { return ['workflows']; }
    public function serviceProviderClass(): ?string { return null; }
    public function entityTypeContributors(): array { return []; }
    public function permissionCatalogContributors(): array { return [self::class]; }
    public function settingsContributors(): array { return []; }
    public function placements(): array { return []; }
    public function rolePresetGrants(): array { return []; }

    public function operationClasses(): array
    {
        return [
            ListWorkflowDefinitionsQuery::class,
            GetWorkflowExecutionStatusQuery::class,
            ListPendingApprovalsQuery::class,
            StartWorkflowAction::class,
            SignalWorkflowExecutionAction::class,
            CreateWorkflowDraftAction::class,
            SubmitApprovalDecisionAction::class,
            ConfigureOooDelegationAction::class,
            CancelWorkflowExecutionAction::class,
            ListAutomationRulesQuery::class,
            DryRunAutomationRuleQuery::class,
            ExplainAutomationRunQuery::class,
            CreateAutomationRuleAction::class,
            UpdateAutomationRuleAction::class,
            CreateSigningEnvelopeAction::class,
            ReadSigningEnvelopeQuery::class,
            StartSigningAttemptAction::class,
            ReadSigningAttemptQuery::class,
            CancelSigningAttemptAction::class,
            ReconcileSigningAttemptAction::class,
            ListSigningProfilesQuery::class,
            SaveSigningProfileAction::class,
            PreparePersonnelCaseAction::class,
            ReadPersonnelCaseQuery::class,
            ListPersonnelCasesQuery::class,
            ReadPersonnelBatchQuery::class,
            SavePersonnelDraftAction::class,
            DecidePersonnelDraftAction::class,
            StopPersonnelBatchAction::class,
            ReadSigningRegistryQuery::class,
            ExportSigningRegistryQuery::class,
            RegisterSigningEnvelopeAction::class,
        ];
    }

    public function eventConsumers(): array
    {
        return [
            new ConsumerRegistration('workflows.auto_core_created', 'core.entity.created.v1', DispatchAutomationEventAction::class, 50, true),
            new ConsumerRegistration('workflows.auto_core_updated', 'core.entity.updated.v1', DispatchAutomationEventAction::class, 50, true),
            new ConsumerRegistration('workflows.auto_sales_stage', 'sales.deal.stage_changed.v1', DispatchAutomationEventAction::class, 50, true),
            new ConsumerRegistration('workflows.auto_tasks_created', 'tasks.task.created.v1', DispatchAutomationEventAction::class, 50, true),
            new ConsumerRegistration('workflows.auto_wf_completed', 'workflows.execution.completed.v1', DispatchAutomationEventAction::class, 50, true),
            new ConsumerRegistration('workflows.signing_evidence_recorded', SigningEvidenceConsumer::EVENT_TYPE, SigningEvidenceConsumer::class, 50, true),
        ];
    }

    public function permissionMetadata(): array
    {
        $metadata = [];
        foreach ($this->permissions() as $permission) {
            if (str_starts_with($permission->key, 'workflows.signing_')) {
                $metadata[$permission->key] = ['legacy_aliases' => [str_replace('signing_', 'signing.', $permission->key)]];
            }
        }

        return $metadata;
    }

    public function permissions(): array
    {
        return array_map(
            static fn (array $p): PermissionDefinition => new PermissionDefinition($p[0], 'workflows', $p[1], $p[1], supportedScopes: PermissionScopes::WORKSPACE, sensitive: $p[2]),
            [
                ['workflows.definition.view', 'View workflow definitions', false],
                ['workflows.definition.edit', 'Create and edit workflow drafts', false],
                ['workflows.execution.view', 'View workflow execution status', false],
                ['workflows.execution.start', 'Start workflow executions', false],
                ['workflows.execution.signal', 'Signal workflow executions', false],
                ['workflows.execution.cancel', 'Cancel workflow executions', true],
                ['workflows.approval.view', 'View pending workflow approvals', false],
                ['workflows.approval.decide', 'Submit approval decisions', true],
                ['workflows.approval.delegate', 'Configure OOO approval delegations', true],
                ['workflows.automation.view', 'View and dry-run automation rules', false],
                ['workflows.automation.manage', 'Create and update automation rules', true],
                ['workflows.signing_envelope.create', 'Create signing envelopes', true],
                ['workflows.signing_envelope.view', 'View signing envelopes and party queue', false],
                ['workflows.signing_attempt.start', 'Start signing attempts for envelope parties', true],
                ['workflows.signing_attempt.view', 'View signing attempt status', false],
                ['workflows.signing_attempt.cancel', 'Cancel in-flight signing attempts', true],
                ['workflows.signing_attempt.reconcile', 'Reconcile uncertain signing attempts', true],
                ['workflows.signing_personnel.preview', 'Preview personnel signing audience', true],
                ['workflows.signing_personnel.manage', 'Manage personnel signing batches', true],
                ['workflows.signing_personnel.view', 'View personnel signing cases', true],
                ['workflows.signing_personnel.draft', 'Manage own personnel draft', false],
                ['workflows.signing_profile.view', 'View signing profiles', false],
                ['workflows.signing_profile.manage', 'Manage signing profiles', true],
                ['workflows.signing_registry.view', 'View signing registry', false],
                ['workflows.signing_registry.register', 'Register signing envelope', true],
                ['workflows.signing_registry.export', 'Export signing registry', true],
            ],
        );
    }

    public function homeApp(): ?string { return $this->cellId(); }
    public function slotContributions(): array { return []; }
    public function adminAssets(): array { return []; }
}
