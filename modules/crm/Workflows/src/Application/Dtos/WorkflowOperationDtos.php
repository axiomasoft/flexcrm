<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Dtos;

final readonly class ListWorkflowCatalogInput
{
    public function __construct(
        public string $catalog,
        public ?string $after = null,
    ) {}
}

final readonly class GetWorkflowCatalogItemInput
{
    public function __construct(
        public string $catalog,
        public string $id,
    ) {}
}

final readonly class CreateWorkflowCatalogItemInput
{
    /**
     * @param array<string, mixed>|null $blueprint
     */
    public function __construct(
        public string $catalog,
        public string $slug,
        public string $kind,
        public ?bool $isActive = null,
        public ?array $blueprint = null,
    ) {}
}

final readonly class UpdateWorkflowCatalogItemInput
{
    /**
     * @param array<string, mixed>|null $blueprint
     */
    public function __construct(
        public string $catalog,
        public string $id,
        public ?string $slug = null,
        public ?string $kind = null,
        public ?bool $isActive = null,
        public ?array $blueprint = null,
    ) {}
}

final readonly class DeleteWorkflowCatalogItemInput
{
    public function __construct(
        public string $catalog,
        public string $id,
    ) {}
}

final readonly class SaveWorkflowDraftInput
{
    /**
     * @param array<string, mixed> $graph
     * @param array<string, mixed> $trigger
     */
    public function __construct(
        public string $id,
        public int $revision,
        public array $graph,
        public array $trigger = [],
    ) {}
}

final readonly class InstallWorkflowTemplateInput
{
    public function __construct(
        public string $id,
        public string $definitionId,
        public int $revision,
    ) {}
}

final readonly class PublishWorkflowDefinitionInput
{
    public function __construct(
        public string $id,
        public int $revision,
    ) {}
}

final readonly class StartWorkflowInstanceInput
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(
        public string $id,
        public string $subjectType,
        public string $subjectId,
        public array $context = [],
    ) {}
}

final readonly class GetWorkflowInstanceInput
{
    public function __construct(
        public string $id,
    ) {}
}

final readonly class CancelWorkflowInstanceInput
{
    public function __construct(
        public string $id,
    ) {}
}

final readonly class ListWorkflowApprovalsInput
{
    public function __construct(
        public ?string $after = null,
    ) {}
}

final readonly class DecideWorkflowApprovalInput
{
    public function __construct(
        public string $id,
        public string $decision,
        public string $assignmentId,
    ) {}
}

final readonly class DelegateWorkflowApprovalInput
{
    public function __construct(
        public string $id,
        public string $assignmentId,
        public string $targetUserId,
        public int $version,
    ) {}
}

final readonly class ListWorkflowIncidentsInput
{
    public function __construct(
        public ?string $after = null,
    ) {}
}

final readonly class RecoverWorkflowIncidentInput
{
    public function __construct(
        public string $id,
        public string $command,
    ) {}
}

final readonly class WorkflowPayloadOutput implements \JsonSerializable
{
    /**
     * @param array<array-key, mixed> $items
     */
    public function __construct(
        public array $items,
    ) {}

    /** @return array<array-key, mixed> */
    public function jsonSerialize(): array
    {
        return $this->items;
    }
}
