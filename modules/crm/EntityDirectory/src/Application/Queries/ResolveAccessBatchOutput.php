<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Queries;

use FlexCrm\Modules\EntityDirectory\Application\Dto\EntityAccessDecisionItemDto;

/**
 * `entities.resolve_access_batch` response: one canonical decision per requested item, in request order.
 * Hidden items (no access OR not found) are byte-for-byte identical anti-oracle payloads.
 */
final readonly class ResolveAccessBatchOutput
{
    /**
     * @param list<EntityAccessDecisionItemDto> $results
     */
    public function __construct(
        public array $results,
    ) {}

    /**
     * @return array{results: list<array{type: string, id: string, visible: bool, allowed_actions: list<string>, acl_version: ?int, lifecycle_state: ?string, principal_group_urn: ?string}>}
     */
    #[\NoDiscard]
    public function toArray(): array
    {
        return [
            'results' => array_map(
                static fn (EntityAccessDecisionItemDto $item): array => $item->toArray(),
                $this->results,
            ),
        ];
    }
}
