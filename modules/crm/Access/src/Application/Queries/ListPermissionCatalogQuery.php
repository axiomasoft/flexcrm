<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Queries;

use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionCatalog;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class ListPermissionCatalogInput
{
    public function __construct(
        public ?string $domain = null,
        public ?string $tariffSlot = null,
        public bool $grantableOnly = false,
    ) {}
}

final readonly class PermissionCatalogItem
{
    /**
     * @param list<string> $supportedScopes
     */
    public function __construct(
        public string $key,
        public string $domain,
        public string $title,
        public string $description,
        public array $supportedScopes,
        public string $tariffSlot,
        public bool $requiresAppSeat,
        public string $riskClass,
        public bool $grantableToCustomRoles,
        public bool $isSystemCapability,
        public string $ownerModule,
    ) {}
}

final readonly class ListPermissionCatalogOutput
{
    /**
     * @param list<PermissionCatalogItem> $permissions
     */
    public function __construct(
        public string $catalogSha256,
        public string $epochTag,
        public array $permissions,
    ) {}
}

#[Operation(
    id: 'access.catalog.list_permissions',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'List compiled permission catalog entries, scopes, risk classes, and FLS metadata.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/access/permissions')]
#[ExposeMcp(
    name: 'access_list_permission_catalog',
    description: 'List compiled permission definitions, supported scopes, tariff slots, and risk classes.',
    readOnlyHint: true,
)]
#[RequiresPermission('access.catalog.view')]
final readonly class ListPermissionCatalogQuery
{
    public function __construct(
        private CompiledPermissionCatalog $catalog,
    ) {}

    #[\NoDiscard]
    public function execute(ListPermissionCatalogInput $in, OperationContext $ctx): ListPermissionCatalogOutput
    {
        $items = [];
        foreach ($this->catalog->allPermissions() as $entry) {
            if ($in->domain !== null && $in->domain !== '' && $entry->domain !== $in->domain) {
                continue;
            }
            if ($in->tariffSlot !== null && $in->tariffSlot !== '' && $entry->tariffSlot !== $in->tariffSlot) {
                continue;
            }
            if ($in->grantableOnly && !$entry->grantableToCustomRoles) {
                continue;
            }

            $items[] = new PermissionCatalogItem(
                key: $entry->key,
                domain: $entry->domain,
                title: $entry->title,
                description: $entry->description,
                supportedScopes: $entry->supportedScopes,
                tariffSlot: $entry->tariffSlot,
                requiresAppSeat: $entry->requiresAppSeat,
                riskClass: $entry->riskClass,
                grantableToCustomRoles: $entry->grantableToCustomRoles,
                isSystemCapability: $entry->isSystemCapability,
                ownerModule: $entry->ownerModule,
            );
        }

        return new ListPermissionCatalogOutput(
            catalogSha256: $this->catalog->catalogSha256,
            epochTag: $this->catalog->epochTag,
            permissions: $items,
        );
    }
}
