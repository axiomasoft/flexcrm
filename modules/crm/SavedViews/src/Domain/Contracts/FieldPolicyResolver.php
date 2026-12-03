<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Domain\Contracts;

use FlexCrm\Sdk\Access\FieldAccessMode;
use FlexCrm\Sdk\Entity\EntityTypeKey;
use FlexCrm\Sdk\Operations\OperationContext;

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
