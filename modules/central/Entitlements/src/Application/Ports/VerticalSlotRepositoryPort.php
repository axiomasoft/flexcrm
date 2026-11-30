<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Ports;

use DateTimeImmutable;
use FlexCrm\Modules\Entitlements\Application\AuthorityGrant;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotWireIdentity;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotWireRequestContext;

interface VerticalSlotRepositoryPort
{
    public function change(
        object $tx,
        SnapshotWireRequestContext $request,
        AuthorityGrant $grant,
        string $slot,
        ?string $version,
        ?DateTimeImmutable $effectiveAt,
        SnapshotWireIdentity $command,
    ): void;
}
