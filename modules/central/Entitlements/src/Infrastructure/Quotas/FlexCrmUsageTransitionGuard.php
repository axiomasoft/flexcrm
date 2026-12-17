<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Quotas;

use Closure;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\CentralDatabase;
use Illuminate\Database\PostgresConnection;
use Tariffler\Quotas\Contracts\UsageTransitionGuard;

final readonly class FlexCrmUsageTransitionGuard implements UsageTransitionGuard
{
    public function __construct(
        private CentralDatabase $database,
        private StateMachineSqlGuard $guard,
    ) {}

    public function reopenWindows(PostgresConnection $db, Closure $update): void
    {
        // StreamStore owns a direct transaction. Settlement reopens windows in the journal transaction.
        $this->database->assertControlPlaneTransaction($db, allowDirect: true);
        $this->guard->runGuarded(
            'tariffler.reopen_windows',
            ['entitlements.trf_stream_windows'],
            static fn () => $update(),
            $db,
        );
    }

    public function casReservation(PostgresConnection $db, Closure $update): void
    {
        $this->database->assertControlPlaneTransaction($db);
        $this->guard->runGuarded(
            'tariffler.cas_reservation',
            ['entitlements.trf_reservations'],
            static fn () => $update(),
            $db,
        );
    }
}
