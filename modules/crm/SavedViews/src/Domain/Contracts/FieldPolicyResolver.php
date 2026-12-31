<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Domain\Contracts;

use FlexCMS\Sdk\Access\FieldAccessMode;
use FlexCMS\Sdk\Entity\EntityTypeKey;
use FlexCMS\Sdk\Operations\OperationContext;

/**
 * Resolves per-field FLS access modes for the active actor and role (`ADR-N19`).
 */
interface FieldPolicyResolver
{
    /**
     * @param list<string> $fields
     * @return array<string, FieldAccessMode>
     */
    public function resolveModes(EntityTypeKey $entityType, array $fields, OperationContext $ctx): array;
}
