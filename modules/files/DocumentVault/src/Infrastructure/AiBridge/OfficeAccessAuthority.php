<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\AiBridge;

use Illuminate\Http\Request;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Documents\Data\Collaboration\CollaborationGrant;

/** Live host authority backed by Tariffler, active-role state and Vaulter AccessResolver. */
interface OfficeAccessAuthority
{
    public function authenticate(Request $request): ?OfficePrincipal;

    public function entitled(OfficePrincipal $principal, string $feature): bool;

    public function allowsResource(OfficePrincipal $principal, ResourceEntry $resource, string $command): bool;

    /** Returns the current four-dimensional permission vector for the authorized grant. */
    public function collaborationVector(OfficePrincipal $principal, CollaborationGrant $grant): ?array;

    /** Returns the server-owned write mode, including journal, or null for an unavailable node. */
    public function writeMode(OfficePrincipal $principal, CollaborationGrant $grant): ?string;
}
