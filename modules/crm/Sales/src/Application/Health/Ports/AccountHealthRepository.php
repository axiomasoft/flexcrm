<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Health\Ports;

use DateTimeImmutable;
use FlexCrm\Modules\Sales\Domain\Health\HealthScores;
use Illuminate\Database\ConnectionInterface;

interface AccountHealthRepository
{
    public function isFeatureEnabled(ConnectionInterface $db, string $accountId, string $featureKey): bool;

    /** @return array<string, mixed>|null */
    public function find(ConnectionInterface $db, string $company, string $record): ?array;

    public function refresh(ConnectionInterface $db, string $company, string $record, HealthScores $scores): void;

    public function createOverride(ConnectionInterface $db, string $company, string $record, string $actor, ?int $score, ?string $band, string $reason, DateTimeImmutable $expiresAt): string;

    public function expireOverrides(ConnectionInterface $db, string $company, string $record): void;
}
