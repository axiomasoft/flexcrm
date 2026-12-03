<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions;

use FlexCrm\Modules\Messenger\Domain\MessengerAccess;

/**
 * Messenger-side client port of the crm EntityAuthority Wire contract (`entities.resolve_access_batch`, CF-10/CF-14).
 *
 * Implementations MUST: refuse to dispatch when the parent budget is below 201 ms (no Wire RPC, no clamp), send the
 * actor context only through signed `FlexCrm-*` headers, run outside any PG transaction (ExternalIoGuard) and treat
 * every non-verifiable answer as unavailable. Results are keyed `"<domain>.<entity>:<uuid>"`; references that the
 * crm cell does not own are absent from the result (unresolvable, not denied).
 */
interface EntityAuthorityResolver
{
    public const int CALLER_MIN_BUDGET_MS = 201;

    public const int MAX_BATCH_ITEMS = 100;

    /**
     * @param list<array{type: string, id: string, min_acl_version?: int}> $refs canonical EntityAuthority references
     * @return array<string, array{visible: bool, allowed_actions: list<string>, acl_version: ?int, lifecycle_state: ?string}>
     */
    public function resolveAccessBatch(MessengerAccess $access, string $purpose, array $refs, int $parentRemainingMs): array;
}
