<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Infrastructure\Vaulter;

use DateTimeImmutable;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentVault\Domain\LegalHold\LegalHoldPlacement;
use FlexCrm\Modules\DocumentVault\Domain\LegalHold\LegalHoldRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Modules\Collab\Application\Revocation\Services\FourVectorPermissionVersionService;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Log;
use Throwable;

final readonly class PublishCollaborationLegalHold implements LegalHoldRepository
{
    public function __construct(
        private LegalHoldRepository $holds,
        private OfficeFilesTransactionContext $transaction,
        private DatabaseManager $database,
        private FourVectorPermissionVersionService $versions,
    ) {}

    public function blocksDeletion(string $company, string $drive, array $nodes): bool
    {
        return $this->holds->blocksDeletion($company, $drive, $nodes);
    }

    public function place(ScopeContext $scope, LegalHoldPlacement $hold): string
    {
        $id = $this->holds->place($scope, $hold);
        try {
            $this->transaction->run($this->database->connection('pgsql'), $scope,
                fn (Connection $db) => $this->versions->publishPendingAfterCommit($db, $scope->scopeId));
        } catch (Throwable $failure) {
            // The hold and its permission versions are already committed.
            Log::warning('Collaboration control for a legal hold is pending delivery.', ['failure' => $failure::class]);
        }

        return $id;
    }

    #[\NoDiscard]
    public function verifyAndConsumeConfirmation(
        string $accountId,
        string $actorUserId,
        string $operationId,
        string $payloadDigest,
        string $confirmationToken,
        DateTimeImmutable $now,
    ): bool {
        return $this->holds->verifyAndConsumeConfirmation(
            $accountId,
            $actorUserId,
            $operationId,
            $payloadDigest,
            $confirmationToken,
            $now,
        );
    }

    #[\NoDiscard]
    public function placeHold(
        string $accountId,
        string $companyId,
        string $scopeType,
        string $scopeId,
        string $holdCategory,
        string $legalBasisCode,
        string $reason,
        string $placedByUserId,
        ?DateTimeImmutable $retainUntil = null,
        ?string $externalRef = null,
        ?string $idempotencyKey = null,
        ?string $jcsDigest = null,
        ?DateTimeImmutable $now = null,
        ?string $activeRoleId = null,
        ?string $traceparent = null,
        ?string $confirmationToken = null,
    ): array {
        return $this->holds->placeHold(
            $accountId,
            $companyId,
            $scopeType,
            $scopeId,
            $holdCategory,
            $legalBasisCode,
            $reason,
            $placedByUserId,
            $retainUntil,
            $externalRef,
            $idempotencyKey,
            $jcsDigest,
            $now,
            $activeRoleId,
            $traceparent,
            $confirmationToken,
        );
    }

    #[\NoDiscard]
    public function evaluateBatch(string $accountId, string $companyId, array $targets): array
    {
        return $this->holds->evaluateBatch($accountId, $companyId, $targets);
    }

    #[\NoDiscard]
    public function findHoldById(string $accountId, string $companyId, string $holdId): ?array
    {
        return $this->holds->findHoldById($accountId, $companyId, $holdId);
    }

    #[\NoDiscard]
    public function releaseHold(
        string $accountId,
        string $companyId,
        string $holdId,
        string $releasedByUserId,
        string $dualControlApproverId,
        string $releaseReason,
        ?string $idempotencyKey = null,
        ?string $jcsDigest = null,
        ?DateTimeImmutable $now = null,
        ?string $activeRoleId = null,
        ?string $traceparent = null,
        ?string $confirmationToken = null,
    ): array {
        return $this->holds->releaseHold(
            $accountId,
            $companyId,
            $holdId,
            $releasedByUserId,
            $dualControlApproverId,
            $releaseReason,
            $idempotencyKey,
            $jcsDigest,
            $now,
            $activeRoleId,
            $traceparent,
            $confirmationToken,
        );
    }
}
