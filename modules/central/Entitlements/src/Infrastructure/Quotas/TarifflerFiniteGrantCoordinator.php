<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Quotas;

use FlexChassis\Kernel\Database\TransactionState;
use FlexCrm\Modules\Entitlements\Application\Ports\FiniteGrantStore;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\CentralDatabase;
use Illuminate\Database\PostgresConnection;
use InvalidArgumentException;
use LogicException;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Quotas\Console\SweepReservations;
use Tariffler\Quotas\Data\AllocationResult;
use Tariffler\Quotas\Data\PreparedCommit;
use Tariffler\Quotas\Data\PreparedReserveCommand;
use Tariffler\Quotas\Data\ReservationReceipt;
use Tariffler\Quotas\Data\UsageFact;
use Tariffler\Quotas\Usage\ReserveUsage;
use Tariffler\Quotas\Usage\SettleUsage;

final readonly class TarifflerFiniteGrantCoordinator implements FiniteGrantStore
{
    public function __construct(
        private ReserveUsage $reserve,
        private SettleUsage $settle,
        private SweepReservations $sweeper,
        private CentralDatabase $database,
    ) {}

    public function prepareReserve(
        CommandIdentity $identity,
        AccessQuery $query,
        string $meter,
        mixed $maximum,
    ): PreparedReserveCommand {
        if (!is_string($maximum) || preg_match('/\A(?:0|[1-9][0-9]{0,37})\z/', $maximum) !== 1) {
            throw new InvalidArgumentException('Maximum must be an exact unsigned decimal string.');
        }

        $this->assertPreparationTx0();

        return $this->reserve->prepareReserve($identity, $query, $meter, $maximum);
    }

    public function executePreparedReserve(PostgresConnection $db, PreparedReserveCommand $prepared): ReservationReceipt
    {
        $this->database->assertControlPlaneTransaction($db);

        return $this->reserve->executePreparedReserve($db, $prepared);
    }

    public function prepareCommit(
        CommandIdentity $identity,
        AccessQuery $query,
        string $reservation,
        UsageFact $fact,
    ): PreparedCommit {
        $this->assertPreparationTx0();

        return $this->settle->prepareCommit($identity, $query, $reservation, $fact);
    }

    public function executePreparedCommit(PostgresConnection $db, PreparedCommit $prepared): AllocationResult
    {
        $this->database->assertControlPlaneTransaction($db);

        return $this->settle->executePreparedCommit($db, $prepared);
    }

    private function assertPreparationTx0(): void
    {
        $control = CentralConnection::database();
        $direct = CentralConnection::database(direct: true);
        if (TransactionState::isOpen($control) || TransactionState::isOpen($direct)) {
            throw new LogicException('Usage commands require an independent commit.');
        }
        if ($control !== $this->database->verifiedControlPlane()
            || $direct !== $this->database->verifiedControlPlane(direct: true)) {
            throw new LogicException('Usage preparation requires the verified control plane.');
        }
    }

    public static function mayDispatch(ReservationReceipt $result, bool $localCasAcquired): bool
    {
        return self::allowsDispatch($result->dispatchAuthorized === true, $result->command->replayed === true, $localCasAcquired);
    }

    public static function allowsDispatch(bool $dispatchAuthorized, bool $replayed, bool $localCasAcquired): bool
    {
        return $dispatchAuthorized && !$replayed && $localCasAcquired;
    }

    /** @return list<ReservationReceipt> */
    public function sweep(int $limit = 100): array
    {
        return ($this->sweeper)($limit);
    }
}
