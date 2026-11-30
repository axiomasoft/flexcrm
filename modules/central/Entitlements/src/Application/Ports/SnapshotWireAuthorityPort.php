<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Ports;

use FlexCrm\Modules\Entitlements\Application\AuthorityGrant;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotWireRequestContext;

interface SnapshotWireAuthorityPort
{
    /** A fresh account-wide Tariffler read grant after checking the caller's admission for the exact Wire operation. */
    public function authorize(SnapshotWireRequestContext $request): AuthorityGrant;

    /** Returns the purchased published version ID after independently authorizing the slot assignment. */
    public function purchasedVersion(SnapshotWireRequestContext $request, string $slot): ?string;
}
