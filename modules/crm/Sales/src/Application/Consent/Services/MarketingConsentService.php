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
