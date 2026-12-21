<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Consent\Services;

use Closure;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Sales\Application\Consent\Ports\MarketingConsentStore;
use FlexCrm\Modules\Sales\Application\Consent\SuppressionReason;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use Illuminate\Database\Connection;

final readonly class MarketingConsentService
{
    public function __construct(private ScopedDatabasePort $database, private MarketingConsentStore $store) {}

    public function stageDelivery(string $recipientId, string $listId, string $deliveryId): void
    {
        $this->forRecipient($recipientId, $listId, function (Connection $db) use ($recipientId, $listId, $deliveryId): void {
            if ($this->store->suppressionLiftMode($db, $recipientId, $listId) !== null
                || !$this->store->hasActiveConsent($db, $recipientId, $listId)) {
                throw SalesProblems::fromCode('marketing_consent_required', 403, 'An active marketing consent is required.');
            }

            $this->store->stageDelivery($db, $recipientId, $listId, $deliveryId);
        });
    }

    /**
     * Evaluate live consent & suppression for a recipient under an existing recipient lock.
     * Returns null when eligible, or a machine-readable exclusion reason otherwise.
     */
    public function checkLiveEligibilityInTransaction(
        Connection $db,
        string $recipientId,
        string $listId,
        string $channel,
        string $purpose,
        string $destinationKeyHex,
        int $destinationKeyVersion = 1,
    ): ?string {
        if ($this->store->suppressionLiftMode($db, $recipientId, $listId) !== null) {
            return 'suppressed';
        }
        if (!$this->store->hasActiveConsent($db, $recipientId, $listId)) {
            return 'consent_revoked';
        }
        $latest = $this->store->latestEvidenceAction(
            $db,
            $recipientId,
            $listId,
            $channel,
            $purpose,
            $destinationKeyHex,
            $destinationKeyVersion,
        );
        if ($latest !== 'grant') {
            return $latest === 'revoke' ? 'consent_revoked' : 'no_consent_evidence';
        }

        return null;
    }

    public function suppressAndRevoke(string $recipientId, string $listId, SuppressionReason $reason): void
    {
        $this->forRecipient($recipientId, $listId, function (Connection $db) use ($recipientId, $listId, $reason): void {
            $this->store->suppress($db, $recipientId, $listId, $reason);
            $this->store->revoke($db, $recipientId, $listId);
        });
    }

    /** The caller must first verify a new opt-in. */
    public function resubscribe(string $recipientId, string $listId): void
    {
        $this->forRecipient($recipientId, $listId, function (Connection $db) use ($recipientId, $listId): void {
            $liftMode = $this->store->suppressionLiftMode($db, $recipientId, $listId);
            if ($liftMode !== null && $liftMode !== SuppressionReason::Unsubscribe->liftMode()) {
                throw SalesProblems::fromCode('suppression_manual_lift_required', 409, 'Manual review is required to lift this suppression.');
            }

            $this->store->restoreConsent($db, $recipientId, $listId);
        });
    }

    /**
     * Record verified consent evidence atomically with the base consent/suppression update under the recipient lock.
     *
     * @return array<string, mixed>
     */
    public function recordEvidence(
        string $recipientId,
        string $listId,
        string $channel,
        string $purpose,
        string $action,
        string $policyVersion,
        string $evidenceRef,
        string $destinationKeyHex,
        int $destinationKeyVersion,
        string $operationId,
        ?SuppressionReason $suppressionReason = null,
        ?string $effectiveAt = null,
    ): array {
        $result = [];
        $this->forRecipient($recipientId, $listId, function (Connection $db) use (
            &$result, $recipientId, $listId, $channel, $purpose, $action,
            $policyVersion, $evidenceRef, $destinationKeyHex, $destinationKeyVersion,
            $operationId, $suppressionReason, $effectiveAt,
        ): void {
            if ($action === 'grant') {
                $liftMode = $this->store->suppressionLiftMode($db, $recipientId, $listId);
                if ($liftMode !== null && $liftMode !== SuppressionReason::Unsubscribe->liftMode()) {
                    throw SalesProblems::fromCode(
                        'suppression_manual_lift_required',
                        409,
                        'Manual review is required to lift this suppression.',
                    );
                }
                $this->store->restoreConsent($db, $recipientId, $listId);
            } elseif ($action === 'revoke') {
                $this->store->ensureRevokedConsentRow($db, $recipientId, $listId);
                $this->store->suppress($db, $recipientId, $listId, $suppressionReason ?? SuppressionReason::Unsubscribe);
                $this->store->revoke($db, $recipientId, $listId);
            } else {
                throw SalesProblems::invalidInput('action must be grant or revoke.');
            }

            $result = $this->store->recordEvidence(
                $db,
                $recipientId,
                $listId,
                $channel,
                $purpose,
                $action,
                $policyVersion,
                $evidenceRef,
                $destinationKeyHex,
                $destinationKeyVersion,
                $operationId,
                $effectiveAt,
            );
        });

        return $result;
    }

    /**
     * Read consent evidence history for a recipient and list.
     *
     * @return array{items: list<array<string, mixed>>, nextCursor: ?string}
     */
    public function readEvidenceHistory(
        string $recipientId,
        string $listId,
        ?string $channel = null,
        ?string $purpose = null,
        ?string $cursor = null,
        int $limit = 50,
    ): array {
        /** @var array{items: list<array<string, mixed>>, nextCursor: ?string} $result */
        $result = $this->database->run(function () use ($recipientId, $listId, $channel, $purpose, $cursor, $limit): array {
            $scope = $this->database->scope();
            if ($scope->scopeId === null || $scope->scopeMode->isSystem()) {
                throw SalesProblems::fromCode('authorization_denied', 403, 'Marketing consent requires a verified company scope.');
            }
            $db = $this->database->connection();

            return $this->store->listEvidence($db, $recipientId, $listId, $channel, $purpose, $cursor, $limit);
        });

        return $result;
    }

    /** @param Closure(Connection): void $work */
    private function forRecipient(string $recipientId, string $listId, Closure $work): void
    {
        $this->database->run(function () use ($recipientId, $listId, $work): void {
            $scope = $this->database->scope();
            if ($scope->scopeId === null || $scope->scopeMode->isSystem()) {
                throw SalesProblems::fromCode('authorization_denied', 403, 'Marketing consent requires a verified company scope.');
            }
            $db = $this->database->connection();
            $this->store->lockRecipient($db, $recipientId, $listId);
            $work($db);
        });
    }
}
