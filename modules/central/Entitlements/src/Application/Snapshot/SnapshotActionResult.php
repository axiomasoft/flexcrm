<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Snapshot;

final readonly class SnapshotActionResult
{
    public function __construct(
        public string $envelopeJson,
        public int $policyEpoch,
        public bool $replayed = false,
    ) {}
}
