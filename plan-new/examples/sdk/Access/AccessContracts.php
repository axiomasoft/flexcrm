<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Access;

enum FieldAccessMode: string
{
    case ReadWrite = 'read_write';
    case ReadOnly = 'read_only';
    case Masked = 'masked';
    case Hidden = 'hidden';
}

final readonly class PermissionDefinition
{
    private const string PATTERN = '/^[a-z][a-z0-9_]{1,23}\.[a-z][a-z0-9_]{1,31}\.[a-z][a-z0-9_]{1,31}$/';

    /**
     * @param string $key Canonical 3-segment key `<domain>.<resource>.<action>` (e.g. `sales.deal.move_stage`)
     * @param list<string> $allowedScopes Supported assignment scopes (`account`, `company`, `department_subtree`, `project`, `pipeline`, `resource`, `own`)
     */
    public function __construct(
        public string $key,
        public string $title,
        public string $tariffSlot = 'plan:base',
        public bool $requiresAppSeat = false,
        public bool $isSystemCapability = false,
        public array $allowedScopes = ['company', 'department_subtree', 'own'],
    ) {
        if (preg_match(self::PATTERN, $key) !== 1) {
            throw new \InvalidArgumentException("Invalid permission key '{$key}'. Expected <domain>.<resource>.<action>.");
        }
    }
}

final readonly class RolePresetGrant
{
    /**
     * @param list<string> $permissions
     */
    public function __construct(
        public string $systemRoleTemplateSlug, // e.g. `company_admin`, `sales_manager`, `chief_accountant`
        public array $permissions,
        public string $defaultScope = 'company',
    ) {}
}

/**
 * Pluggable module/vertical permission contributor replacing monolithic SystemRoleCatalogDefinition.
 * Adapted in `modules/crm/Access` to `AzGuard\Contracts\Sources\ProvidesPermissions`.
 */
interface PermissionCatalogContributor
{
    public function contributorId(): string;

    /**
     * @return list<PermissionDefinition>
     */
    public function permissions(): array;

    /**
     * Default template grants seeded for new accounts without hardcoding vertical slugs inside Access.
     *
     * @return list<RolePresetGrant>
     */
    public function rolePresetGrants(): array;
}
