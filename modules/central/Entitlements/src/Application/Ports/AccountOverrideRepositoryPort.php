<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Ports;

use DateTimeImmutable;

interface AccountOverrideRepositoryPort
{
    /**
     * @param  array<string, mixed>|null  $value
     */
    public function applyOverride(
        string $accountId,
        string $overrideKey,
        string $featureKey,
        string $action,
        DateTimeImmutable $from,
        ?DateTimeImmutable $until,
        int $revision,
        string $operationId,
        string $actorId,
        ?string $assignmentId = null,
        ?array $value = null,
    ): string;

    public function revokeOverride(
        string $accountId,
        string $overrideKey,
        DateTimeImmutable $from,
        ?DateTimeImmutable $until,
        int $revision,
        string $operationId,
        string $actorId,
        string $reason,
    ): string;
}
