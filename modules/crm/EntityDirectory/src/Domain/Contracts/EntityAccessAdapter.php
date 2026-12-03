<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Domain\Contracts;

use FlexCrm\Sdk\Entity\EntityAccessDecision;
use FlexCrm\Sdk\Entity\EntityAccessRequestItem;
use FlexCrm\Sdk\Entity\EntityRef;
use FlexCrm\Sdk\Entity\EntitySummaryItem;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Per-owner-module access adapter behind the EntityAuthority (CF-10).
 *
 * Owning modules (Sales, Tasks, Projects, SmartProcesses, verticals, ...) implement this port for their entity
 * types; EntityDirectory never reads their tables directly. The actor identity, active role and licensed app slots
 * are taken ONLY from the signed OperationContext. Missing keys in any result map are treated as "hidden" (fail
 * closed) and are indistinguishable from non-existent records (anti-oracle).
 */
interface EntityAccessAdapter
{
    /**
     * Supported entity type keys; `<domain>.*` declares a whole domain (e.g. `sp.*`, `vert_construction.*`).
     *
     * @return list<string>
     */
    public function supportedTypes(): array;

    /**
     * @param list<EntityAccessRequestItem> $items
     * @return array<string, EntityAccessDecision> keyed by EntityRef::toUrn()
     */
    public function resolveAccess(array $items, OperationContext $ctx): array;

    /**
     * Existence probe for system integrity / 152-FZ erasure workers only.
     *
     * @param list<EntityRef> $refs
     * @return array<string, bool> keyed by EntityRef::toUrn()
     */
    public function exists(array $refs, OperationContext $ctx): array;

    /**
     * FLS-projected preview cards of records the actor can see.
     *
     * @param list<EntityRef> $refs
     * @return array<string, EntitySummaryItem> keyed by EntityRef::toUrn()
     */
    public function summaries(array $refs, OperationContext $ctx): array;
}
