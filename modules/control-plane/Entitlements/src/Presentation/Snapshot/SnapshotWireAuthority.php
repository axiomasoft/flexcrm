<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Presentation\Snapshot;

use FlexChassis\Wire\Server\WireCall;
use FlexCrm\Modules\Entitlements\Application\AuthorityGrant;

interface SnapshotWireAuthority
{
    /** A fresh account-wide Tariffler read grant after checking the caller's admission for the exact Wire operation. */
    public function authorize(WireCall $call): AuthorityGrant;

    /** Returns the purchased published version ID after independently authorizing the slot assignment. */
    public function purchasedVersion(WireCall $call, string $slot): ?string;
}
