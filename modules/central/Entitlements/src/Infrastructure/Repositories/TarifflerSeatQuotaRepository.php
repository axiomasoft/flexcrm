<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Repositories;

use FlexCrm\Modules\Entitlements\Application\AuthorityContext;
use FlexCrm\Modules\Entitlements\Application\AuthorityGrant;
use FlexCrm\Modules\Entitlements\Application\Ports\DeadlineClock;
use FlexCrm\Modules\Entitlements\Application\Ports\SeatQuotaRepository;
use FlexCrm\Modules\Entitlements\Application\Quotas\QuotaCommandResult;
use FlexCrm\Modules\Entitlements\Domain\QuotaMetrics;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\CentralDatabase;
use FlexCrm\Modules\Entitlements\Infrastructure\Quotas\TarifflerSeatOccupancyHandler;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\SnapshotAuthorityGrants;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\CommandReceipt;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Meters\SeatOccupancy;

final readonly class TarifflerSeatQuotaRepository implements SeatQuotaRepository
{
    public function __construct(
        private CentralDatabase $database,
        private SnapshotAuthorityGrants $grants,
        private AuthorityContext $authority,
        private TarifflerSeatOccupancyHandler $seats,
    ) {}

    public function acquire(
        string $accountId,
        string $issuerCell,
        string $operationId,
        string $idempotencyKey,
        string $seatHolderId,
        DeadlineClock $deadline,
    ): QuotaCommandResult {
        return $this->run($accountId, $issuerCell, $operationId, $idempotencyKey, $seatHolderId, null, false, $deadline);
    }

    public function release(
        string $accountId,
        string $issuerCell,
        string $operationId,
        string $idempotencyKey,
        string $seatHolderId,
        ?string $allocationRef,
        DeadlineClock $deadline,
    ): QuotaCommandResult {
        return $this->run($accountId, $issuerCell, $operationId, $idempotencyKey, $seatHolderId, $allocationRef, true, $deadline);
    }

    private function run(
        string $accountId,
        string $issuerCell,
        string $operationId,
        string $idempotencyKey,
        string $seatHolderId,
        ?string $allocationRef,
        bool $release,
        DeadlineClock $deadline,
    ): QuotaCommandResult {
        $db = $this->database->verifiedControlPlane();
        $grant = $this->grants->forAccount($db, $accountId, $operationId);
        $space = new Ref('tariffler', 'space', $grant->spaceId);
        $accountRef = new Ref('flexcrm', 'account', $accountId);
        $query = new AccessQuery($space, new Ref('flexcrm', $grant->actorType, $grant->actorId), $accountRef, QuotaMetrics::SEAT_METRIC);
        $source = new Ref('flexcrm', $issuerCell, $accountId);
        $pool = TarifflerSeatOccupancyHandler::pool($db, $grant->spaceId, $accountRef, QuotaMetrics::SEAT_METRIC, PoolMode::Seats);
        $holderQuery = TarifflerSeatOccupancyHandler::holderQuery($query, $seatHolderId);
        if ($release && $allocationRef === null) {
            $allocationRef = $this->seats->legacyReleaseRef($db, $holderQuery, $pool, $idempotencyKey, $operationId);
        }
        $identity = CommandIdentity::fromPayload(
            $space,
            $source,
            $release ? SeatOccupancy::RELEASE : SeatOccupancy::ACQUIRE,
            $idempotencyKey,
            SeatOccupancy::input($holderQuery, $pool, $allocationRef),
        );
        $deadline->statementTimeoutMs();
        $receipt = $this->authority->withVerifiedGrant(
            new AuthorityGrant(
                $grant->spaceId, $grant->accountId, $grant->actorType, $grant->actorId, $identity->kind,
                null, $identity->operationKey, $grant->authorityEpoch, $grant->sourceSequence,
                $grant->checkedAt, $grant->expiresAt, $identity->inputDigest,
            ),
            fn (): CommandReceipt => $this->seats->change($db, $identity, $query, $holderQuery, $pool, $allocationRef),
        );

        return QuotaReceiptMapper::toResult($receipt, 'seat_holder_id', $seatHolderId);
    }
}
