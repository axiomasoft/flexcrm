<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Queries;

use FlexCrm\Modules\EntityDirectory\Domain\Services\EntityTypeRegistry;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class ListEntityTypesInput
{
    public function __construct(
        public ?string $ownerModule = null,
    ) {}
}

final readonly class EntityTypeListItem
{
    public function __construct(
        public string $entityTypeKey,
        public string $ownerModule,
        public string $title,
    ) {}
}

final readonly class ListEntityTypesOutput
{
    /**
     * @param list<EntityTypeListItem> $entityTypes
     */
    public function __construct(
        public array $entityTypes,
        public int $totalCount,
    ) {}
}

#[Operation(
    id: 'entities.types.list',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'List registered AOT and runtime entity types in the EntityDirectory registry.',
)]
#[ExposeMcp(
    name: 'entities_list_types',
    description: 'List registered CRM and smart-process entity types available in EntityDirectory.',
    readOnlyHint: true,
)]
#[RequiresPermission('entities.type.view')]
#[RequiresEntitlement(featureKey: 'ai.mcp.enabled', appSlot: 'plan:base')]
final readonly class ListEntityTypesQuery
{
    public function __construct(
        private EntityTypeRegistry $registry,
    ) {}

    #[\NoDiscard]
    public function execute(ListEntityTypesInput $in, OperationContext $ctx): ListEntityTypesOutput
    {
        $items = [];
        foreach ($this->registry->allAot() as $descriptor) {
            if ($in->ownerModule !== null && $in->ownerModule !== '' && $descriptor->ownerModule !== $in->ownerModule) {
                continue;
            }
            $items[] = new EntityTypeListItem(
                entityTypeKey: $descriptor->key->value,
                ownerModule: $descriptor->ownerModule,
                title: $descriptor->label,
            );
        }

        return new ListEntityTypesOutput(
            entityTypes: $items,
            totalCount: count($items),
        );
    }
}
