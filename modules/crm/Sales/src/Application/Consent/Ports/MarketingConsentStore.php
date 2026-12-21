<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Consent\Ports;

use FlexCrm\Modules\Sales\Application\Consent\SuppressionReason;
use Illuminate\Database\Connection;

/**
 * SQL operations on an already bound company connection.
 *
 * The recipient-and-list lock must serialize consent and suppression even when neither row exists.
 * Suppression upserts must preserve manual-only suppression when a later reason is less restrictive.
 */
interface MarketingConsentStore
{
    public function lockRecipient(Connection $db, string $recipientId, string $listId): void;

    public function hasActiveConsent(Connection $db, string $recipientId, string $listId): bool;

    public function suppressionLiftMode(Connection $db, string $recipientId, string $listId): ?string;

    public function suppress(Connection $db, string $recipientId, string $listId, SuppressionReason $reason): void;

    public function revoke(Connection $db, string $recipientId, string $listId): void;

    /** Remove an automatically liftable suppression and record fresh consent. */
    public function restoreConsent(Connection $db, string $recipientId, string $listId): void;

    /** Write an idempotent local delivery intent. The caller must dispatch it only after commit. */
    public function stageDelivery(Connection $db, string $recipientId, string $listId, string $deliveryId): void;

    /** Check whether a previously staged delivery intent was cancelled (e.g. by unsubscribe/suppression). */
    public function isDeliveryIntentCancelled(Connection $db, string $deliveryId): bool;

    /** Cancel a staged delivery intent under the active recipient lock. */
    public function cancelDeliveryIntent(Connection $db, string $deliveryId): void;

    /** Ensure a revoked marketing_consents row exists so consent_evidence FK is satisfied on direct revoke. */
    public function ensureRevokedConsentRow(Connection $db, string $recipientId, string $listId): void;

    /**
     * Append a verified consent evidence record under the active recipient lock.
     *
     * @return array<string, mixed>
     */
    public function recordEvidence(
        Connection $db,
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
        ?string $effectiveAt = null,
    ): array;

    /** Return latest evidence action ('grant'|'revoke') for the exact recipient, list, channel, purpose, and destination key. */
    public function latestEvidenceAction(
        Connection $db,
        string $recipientId,
        string $listId,
        string $channel,
        string $purpose,
        string $destinationKeyHex,
        int $destinationKeyVersion = 1,
    ): ?string;

    /**
     * List consent evidence history without exposing raw addresses or private evidence bodies.
     *
     * @return array{items: list<array<string, mixed>>, nextCursor: ?string}
     */
    public function listEvidence(
        Connection $db,
        string $recipientId,
        string $listId,
        ?string $channel = null,
        ?string $purpose = null,
        ?string $cursor = null,
        int $limit = 50,
    ): array;
}
