<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Domain\Contracts;

use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\PlacementMatchContext;

/**
 * Resolves live authorization, entitlement, seat pool, and placement toggle state
 * from an authenticated `AccessProof` without fabricating seats or defaults.
 */
interface SiblingConnectionStatusContextResolver
{
    /**
     * @return array{
     *   context: PlacementMatchContext,
     *   actor_roles: list<string>,
     *   seat_snapshot: ?array<string, mixed>,
     *   seat_pool_metadata: ?array<string, mixed>,
     *   owner_decision: ?array<string, mixed>,
     *   permissions_version: string,
     *   f1_read_only_profile: bool,
     *   adapter_version: string,
     *   ui_schema_version: string,
     *   transport_version: string,
     *   enabled_placement_codes: list<string>,
     *   enabled_company_ids: list<string>,
     *   disabled_placements_by_company: array<string, list<string>>,
     *   environment: string,
     *   owner_contact: ?string
     * }|null
     */
    public function resolve(AccessProof $proof): ?array;
}
