<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Queries;

use FlexCrm\Modules\Access\Domain\Contracts\RoleRepository;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class ListRolesInput
{
    public function __construct(
        public bool $includeArchived = false,
        public ?string $requiredAppSlot = null,
    ) {}
}

final readonly class RoleSummaryItem
{
    public function __construct(
        public string $roleId,
        public string $slug,
        public string $name,
        public ?string $archetype,
        public ?string $requiredAppSlot,
        public bool $isSystem,
        public bool $isArchived,
        public int $version,
    ) {}
}

final readonly class ListRolesOutput
{
    /**
     * @param list<RoleSummaryItem> $roles
     */
    public function __construct(
        public array $roles,
        public int $totalCount,
    ) {}
}

#[Operation(
    id: 'access.roles.list',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'List neutral system archetype roles and custom tenant roles.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/access/roles')]
#[ExposeMcp(
    name: 'access_list_roles',
    description: 'List neutral system archetype roles and custom tenant roles for the account.',
    readOnlyHint: true,
)]
#[RequiresPermission('access.roles.view')]
final readonly class ListRolesQuery
{
    public function __construct(
        private RoleRepository $roles,
    ) {}

    #[\NoDiscard]
    public function execute(ListRolesInput $in, OperationContext $ctx): ListRolesOutput
    {
        $records = $this->roles->findAllForAccount($ctx->accountId->value, $in->includeArchived);
        $items = [];

        foreach ($records as $record) {
            if ($in->requiredAppSlot !== null && $in->requiredAppSlot !== ''
                && $record['required_app_slot'] !== $in->requiredAppSlot) {
                continue;
            }

            $items[] = new RoleSummaryItem(
                roleId: $record['id'],
                slug: $record['slug'],
                name: $record['name'],
                archetype: $record['archetype'],
                requiredAppSlot: $record['required_app_slot'],
                isSystem: $record['is_system'],
                isArchived: $record['is_archived'],
                version: $record['version'],
            );
        }

        return new ListRolesOutput(
            roles: $items,
            totalCount: count($items),
        );
    }
}
