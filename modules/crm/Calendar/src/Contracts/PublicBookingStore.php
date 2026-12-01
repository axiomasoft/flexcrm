<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Contracts;

use DateTimeImmutable;
use Illuminate\Database\Connection;

interface PublicBookingStore
{
    public function resolve(Connection $db, string $company, string $token, bool $lock): object;

    public function hostBusy(Connection $db, string $company, array $hosts, DateTimeImmutable $from, DateTimeImmutable $until): array;

    public function lockHosts(Connection $db, string $company, array $hosts): void;

    public function activeCount(Connection $db, object $type): int;

    public function hold(Connection $db, object $type, array $hosts, DateTimeImmutable $from, DateTimeImmutable $until,
        DateTimeImmutable $expires, string $capabilityHash): string;

    public function confirm(Connection $db, object $type, string $id, string $hash, string $maskedIp, string $consentVersion): void;

    public function create(Connection $db, string $company, string $token, array $fields): void;

    public function expire(Connection $db, string $company, string $id): bool;
}
