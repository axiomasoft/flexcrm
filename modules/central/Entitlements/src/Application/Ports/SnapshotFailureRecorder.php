<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Ports;

interface SnapshotFailureRecorder
{
    public function fail(string $code, int $status, string $detail, bool $retryable = false, ?int $retryAfter = null): never;
}
