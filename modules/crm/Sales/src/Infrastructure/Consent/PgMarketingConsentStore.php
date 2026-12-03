<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Consent;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Sales\Application\Consent\Ports\MarketingConsentStore;
use FlexCrm\Modules\Sales\Application\Consent\SuppressionReason;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use LogicException;

final readonly class PgMarketingConsentStore implements MarketingConsentStore
{
    public function __construct(private ScopedDatabasePort $database) {}

    public function lockRecipient(Connection $db, string $recipientId, string $listId): void
    {
        $scope = $this->key($db, $recipientId, $listId);
        $acquired = $db->scalar(
            'SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 4917))',
            [implode(':', $scope)],
            false,
        );
        if ($acquired !== true) {
            throw SalesProblems::fromCode('command_in_progress', 409, 'Consent is being updated. Retry the request.', true);
        }
    }

    public function hasActiveConsent(Connection $db, string $recipientId, string $listId): bool
    {
        return $db->table('crm.marketing_consents')->useWritePdo()
            ->where($this->key($db, $recipientId, $listId))->whereNull('revoked_at')->exists();
    }

    public function suppressionLiftMode(Connection $db, string $recipientId, string $listId): ?string
    {
        return $db->table('crm.marketing_suppressions')->useWritePdo()
            ->where($this->key($db, $recipientId, $listId))->value('lift_mode');
    }

    public function suppress(Connection $db, string $recipientId, string $listId, SuppressionReason $reason): void
    {
        $key = $this->key($db, $recipientId, $listId);
        $db->statement(<<<'SQL'
            INSERT INTO crm.marketing_suppressions AS existing (company_id, recipient_id, list_id, reason, lift_mode)
            VALUES (?, ?, ?, ?, ?)
            ON CONFLICT (company_id, recipient_id, list_id) DO UPDATE
            SET reason = EXCLUDED.reason, lift_mode = EXCLUDED.lift_mode
            WHERE existing.lift_mode <> 'manual_only' OR EXCLUDED.lift_mode = 'manual_only'
            SQL, [...array_values($key), $reason->value, $reason->liftMode()]);
        $db->table('crm.marketing_delivery_intents')->where($key)->whereNull('cancelled_at')
            ->update(['cancelled_at' => $db->raw('pg_catalog.clock_timestamp()')]);
    }

    public function revoke(Connection $db, string $recipientId, string $listId): void
    {
        $db->table('crm.marketing_consents')->where($this->key($db, $recipientId, $listId))
            ->whereNull('revoked_at')->update(['revoked_at' => $db->raw('pg_catalog.clock_timestamp()')]);
    }

    public function restoreConsent(Connection $db, string $recipientId, string $listId): void
    {
        $key = $this->key($db, $recipientId, $listId);
        $db->table('crm.marketing_suppressions')->where($key)->where('lift_mode', 'resubscribe')->delete();
        $db->table('crm.marketing_consents')->upsert([$key + [
            'granted_at' => $db->raw('pg_catalog.clock_timestamp()'), 'revoked_at' => null,
        ]], array_keys($key), ['granted_at', 'revoked_at']);
    }

    public function stageDelivery(Connection $db, string $recipientId, string $listId, string $deliveryId): void
    {
        $key = $this->key($db, $recipientId, $listId);
        if (!Str::isUuid($deliveryId)) {
            throw SalesProblems::invalidInput();
        }
        $intents = $db->table('crm.marketing_delivery_intents');
        $inserted = $intents->insertOrIgnore($key + ['delivery_id' => $deliveryId]);
        if ($inserted === 0 && !$intents->useWritePdo()->where($key)->where('delivery_id', $deliveryId)
            ->whereNull('cancelled_at')->exists()) {
            throw SalesProblems::fromCode('idempotency_payload_mismatch', 409, 'The delivery identifier is already in use.');
        }
    }

    /** @return array{company_id: string, recipient_id: string, list_id: string} */
    private function key(Connection $db, string $recipientId, string $listId): array
    {
        if (!Str::isUuid($recipientId) || !Str::isUuid($listId)) {
            throw SalesProblems::invalidInput();
        }
        if (!$this->database->isActive() || $this->database->connection() !== $db || $db->transactionLevel() !== 1) {
            throw new LogicException('Consent storage requires the root company transaction.');
        }

        return [
            'company_id' => $this->database->scope()->scopeId ?? throw new LogicException('Missing company scope.'),
            'recipient_id' => strtolower($recipientId), 'list_id' => strtolower($listId),
        ];
    }
}
