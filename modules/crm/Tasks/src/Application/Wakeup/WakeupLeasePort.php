<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Wakeup;

use DateTimeImmutable;
use FlexCrm\Modules\Tasks\Contracts\WakeupContext;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupOutcome;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry;
use Illuminate\Database\ConnectionInterface;

interface WakeupLeasePort
{
    /**
     * @param list<WakeupTypeRegistry> $types
     * @return list<WakeupContext>
     */
    public function claim(ConnectionInterface $db, string $worker, array $types, int $perType, int $leaseSeconds): array;

    public function renew(ConnectionInterface $db, WakeupContext $lease, int $leaseSeconds): bool;

    public function active(ConnectionInterface $db, WakeupContext $lease): bool;

    public function complete(
        ConnectionInterface $db,
        WakeupContext $lease,
        WakeupOutcome $outcome,
        ?DateTimeImmutable $retryAt = null,
        ?string $error = null,
    ): bool;
}
