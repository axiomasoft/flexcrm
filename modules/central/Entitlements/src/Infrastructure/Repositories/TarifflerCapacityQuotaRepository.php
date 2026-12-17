<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Repositories;

use FlexCrm\Modules\Entitlements\Application\AuthorityContext;
use FlexCrm\Modules\Entitlements\Application\AuthorityGrant;
use FlexCrm\Modules\Entitlements\Application\Ports\CapacityQuotaRepository;
use FlexCrm\Modules\Entitlements\Application\Ports\DeadlineClock;
use FlexCrm\Modules\Entitlements\Application\Quotas\QuotaCommandResult;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\CentralDatabase;
use FlexCrm\Modules\Entitlements\Infrastructure\Quotas\TarifflerCapacityQuotaHandler;
use FlexCrm\Modules\Entitlements\Infrastructure\Quotas\TarifflerSeatOccupancyHandler;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\SnapshotAuthorityGrants;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\CommandReceipt;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Enums\PoolMode;

final readonly class TarifflerCapacityQuotaRepository implements CapacityQuotaRepository
{
    public function __construct(
        private CentralDatabase $database,
        private SnapshotAuthorityGrants $grants,
        private AuthorityContext $authority,
        private TarifflerCapacityQuotaHandler $capacity,
    ) {}

    public function acquire(
        string $accountId,
        string $issuerCell,
        string $operationId,
        string $idempotencyKey,
        string $metricKey,
        string $resourceId,
        string $amountMinor,
        DeadlineClock $deadline,
    ): QuotaCommandResult {
        return $this->run($accountId, $issuerCell, $operationId, $idempotencyKey, $metricKey, $resourceId, null, $amountMinor, $deadline);
    }

    public function release(
        string $accountId,
        string $issuerCell,
        string $operationId,
        string $idempotencyKey,
        string $metricKey,
        string $resourceId,
        string $allocationRef,
        DeadlineClock $deadline,
    ): QuotaCommandResult {
        return $this->run($accountId, $issuerCell, $operationId, $idempotencyKey, $metricKey, $resourceId, $allocationRef, null, $deadline);
    }

    private function run(
        string $accountId,
        string $issuerCell,
        string $operationId,
        string $idempotencyKey,
        string $metricKey,
        string $resourceId,
        ?string $allocationRef,
        ?string $amountMinor,
        DeadlineClock $deadline,
    ): QuotaCommandResult {
        $db = $this->database->verifiedControlPlane();
        $grant = $this->grants->forAccount($db, $accountId, $operationId);
        $space = new Ref('tariffler', 'space', $grant->spaceId);
        $accountRef = new Ref('flexcrm', 'account', $accountId);
        $query = new AccessQuery($space, new Ref('flexcrm', $grant->actorType, $grant->actorId), $accountRef, $metricKey);
        $source = new Ref('flexcrm', $issuerCell, $accountId);
        $pool = TarifflerSeatOccupancyHandler::pool($db, $grant->spaceId, $accountRef, $metricKey, PoolMode::Capacity);
        $identity = TarifflerCapacityQuotaHandler::identity($query, $source, $idempotencyKey, $pool, $resourceId, $allocationRef, $amountMinor);
        $deadline->statementTimeoutMs();
        $receipt = $this->authority->withVerifiedGrant(
            new AuthorityGrant(
                $grant->spaceId, $grant->accountId, $grant->actorType, $grant->actorId, $identity->kind,
                null, $identity->operationKey, $grant->authorityEpoch, $grant->sourceSequence,
                $grant->checkedAt, $grant->expiresAt, $identity->inputDigest,
            ),
            fn (): CommandReceipt => $this->capacity->change(
                $db, $identity, $query, $pool, $resourceId, $allocationRef, $amountMinor, $deadline,
            ),
        );

        return QuotaReceiptMapper::toResult($receipt, 'resource_id', $resourceId);
    }
}
