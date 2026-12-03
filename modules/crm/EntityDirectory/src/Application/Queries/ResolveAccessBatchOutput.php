<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Queries;

/**
 * `entities.resolve_access_batch` response: one canonical decision per requested item, in request order.
 * Hidden items (no access OR not found) are byte-for-byte identical anti-oracle payloads.
 */
final readonly class ResolveAccessBatchOutput
{
    /**
     * @param list<array{type: string, id: string, visible: bool, allowed_actions: list<string>, acl_version: ?int, lifecycle_state: ?string, principal_group_urn: ?string}> $results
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
        return ['results' => $this->results];
    }
}
