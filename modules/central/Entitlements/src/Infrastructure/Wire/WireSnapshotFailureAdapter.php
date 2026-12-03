<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Wire;

use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Entitlements\Application\Ports\SnapshotFailureRecorder;

final readonly class WireSnapshotFailureAdapter implements SnapshotFailureRecorder
{
    public function fail(string $code, int $status, string $detail, bool $retryable = false, ?int $retryAfter = null): never
    {
        throw new WireError($code, $status, $detail, $retryable, $retryAfter);
    }
}
