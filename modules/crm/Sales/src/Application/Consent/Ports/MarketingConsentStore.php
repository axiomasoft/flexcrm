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
}
