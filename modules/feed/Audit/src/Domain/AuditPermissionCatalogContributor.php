<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Domain;

use Flex\Sdk\Access\PermissionCatalogContributor;
use Flex\Sdk\Access\PermissionDefinition;
use Flex\Sdk\Access\RolePresetGrant;

final readonly class AuditPermissionCatalogContributor implements PermissionCatalogContributor
{
    public function permissions(): array
    {
        return [
            new PermissionDefinition('audit.log.view', 'audit', 'View audit log and proofs', 'Inspect immutable audit records and verify Merkle proofs.', ['account', 'company']),
            new PermissionDefinition('audit.log.export', 'audit', 'Export compliance audit bundles', 'Generate signed compliance exports of audit records.', ['account', 'company'], sensitive: true),
        ];
    }

    public function rolePresetGrants(): array
    {
        return [
            new RolePresetGrant('auditor', ['audit.log.view', 'audit.log.export']),
        ];
    }
}
