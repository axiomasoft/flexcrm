<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Ports;

use DateTimeImmutable;
use FlexCrm\Modules\Entitlements\Application\AuthorityGrant;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotPolicy as SnapshotPolicyData;

interface SnapshotPolicy
{
    /** @return array{array<string, bool>, array<string, string|null>, list<string>} */
    public function decisions(
        object $tx,
        AuthorityGrant $grant,
        DateTimeImmutable $effectiveAt,
        ?int $mutationEpoch = null,
    ): array;

    /**
     * @param  array<string, bool>  $features
     * @param  array<string, string|null>  $limits
     */
    public function policy(
        object $tx,
        AuthorityGrant $grant,
        int $epoch,
        DateTimeImmutable $time,
        array $features,
        array $limits,
    ): SnapshotPolicyData;
}
