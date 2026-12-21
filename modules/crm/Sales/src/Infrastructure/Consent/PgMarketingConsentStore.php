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
        return $db->table('sales.marketing_consents')->useWritePdo()
            ->where($this->key($db, $recipientId, $listId))->whereNull('revoked_at')->exists();
    }

    public function suppressionLiftMode(Connection $db, string $recipientId, string $listId): ?string
    {
        return $db->table('sales.marketing_suppressions')->useWritePdo()
            ->where($this->key($db, $recipientId, $listId))->value('lift_mode');
    }

    public function suppress(Connection $db, string $recipientId, string $listId, SuppressionReason $reason): void
    {
        $key = $this->key($db, $recipientId, $listId);
        $db->statement(<<<'SQL'
            INSERT INTO sales.marketing_suppressions AS existing (company_id, recipient_id, list_id, reason, lift_mode)
            VALUES (?, ?, ?, ?, ?)
            ON CONFLICT (company_id, recipient_id, list_id) DO UPDATE
            SET reason = EXCLUDED.reason, lift_mode = EXCLUDED.lift_mode
            WHERE existing.lift_mode <> 'manual_only' OR EXCLUDED.lift_mode = 'manual_only'
            SQL, [...array_values($key), $reason->value, $reason->liftMode()]);
        $db->table('sales.marketing_delivery_intents')->where($key)->whereNull('cancelled_at')
            ->update(['cancelled_at' => $db->raw('pg_catalog.clock_timestamp()')]);
    }

    public function revoke(Connection $db, string $recipientId, string $listId): void
    {
        $db->table('sales.marketing_consents')->where($this->key($db, $recipientId, $listId))
            ->whereNull('revoked_at')->update(['revoked_at' => $db->raw('pg_catalog.clock_timestamp()')]);
    }

    public function restoreConsent(Connection $db, string $recipientId, string $listId): void
    {
        $key = $this->key($db, $recipientId, $listId);
        $db->table('sales.marketing_suppressions')->where($key)->where('lift_mode', 'resubscribe')->delete();
        $db->table('sales.marketing_consents')->upsert([$key + [
            'granted_at' => $db->raw('pg_catalog.clock_timestamp()'), 'revoked_at' => null,
        ]], array_keys($key), ['granted_at', 'revoked_at']);
    }

    public function stageDelivery(Connection $db, string $recipientId, string $listId, string $deliveryId): void
    {
        $key = $this->key($db, $recipientId, $listId);
        if (!Str::isUuid($deliveryId)) {
            throw SalesProblems::invalidInput();
        }
        $intents = $db->table('sales.marketing_delivery_intents');
        $inserted = $intents->insertOrIgnore($key + ['delivery_id' => $deliveryId]);
        if ($inserted === 0 && !$intents->useWritePdo()->where($key)->where('delivery_id', $deliveryId)
            ->whereNull('cancelled_at')->exists()) {
            throw SalesProblems::fromCode('idempotency_payload_mismatch', 409, 'The delivery identifier is already in use.');
        }
    }

    public function isDeliveryIntentCancelled(Connection $db, string $deliveryId): bool
    {
        if (!Str::isUuid($deliveryId)) {
            throw SalesProblems::invalidInput();
        }
        $companyId = $this->database->scope()->scopeId ?? throw new LogicException('Missing company scope.');
        $cancelledAt = $db->table('sales.marketing_delivery_intents')->useWritePdo()
            ->where('company_id', $companyId)
            ->where('delivery_id', strtolower($deliveryId))
            ->value('cancelled_at');

        return $cancelledAt !== null;
    }

    public function cancelDeliveryIntent(Connection $db, string $deliveryId): void
    {
        if (!Str::isUuid($deliveryId)) {
            throw SalesProblems::invalidInput();
        }
        $companyId = $this->database->scope()->scopeId ?? throw new LogicException('Missing company scope.');
        $db->table('sales.marketing_delivery_intents')
            ->where('company_id', $companyId)
            ->where('delivery_id', strtolower($deliveryId))
            ->whereNull('cancelled_at')
            ->update(['cancelled_at' => $db->raw('pg_catalog.clock_timestamp()')]);
    }

    public function ensureRevokedConsentRow(Connection $db, string $recipientId, string $listId): void
    {
        $key = $this->key($db, $recipientId, $listId);
        $db->statement(<<<'SQL'
            INSERT INTO sales.marketing_consents (company_id, recipient_id, list_id, granted_at, revoked_at)
            VALUES (?, ?, ?, pg_catalog.clock_timestamp(), pg_catalog.clock_timestamp())
            ON CONFLICT (company_id, recipient_id, list_id) DO NOTHING
            SQL, array_values($key));
    }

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
    ): array {
        $key = $this->key($db, $recipientId, $listId);
        if (!Str::isUuid($evidenceRef) || !Str::isUuid($operationId) || !preg_match('/\A[0-9a-f]{64}\z/i', $destinationKeyHex)) {
            throw SalesProblems::invalidInput();
        }
        $destHex = strtolower($destinationKeyHex);
        $existing = $db->selectOne(<<<'SQL'
            SELECT id, recipient_id, list_id, channel, purpose, policy_version, evidence_ref,
                   action, revision, effective_at, destination_key_version, operation_id, created_at
            FROM sales.consent_evidence
            WHERE company_id = ? AND operation_id = ?
            SQL, [$key['company_id'], strtolower($operationId)]);
        if ($existing !== null) {
            return $this->formatEvidenceRow((array) $existing);
        }

        $nextRevision = (int) ($db->scalar(<<<'SQL'
            SELECT COALESCE(MAX(revision), 0) + 1
            FROM sales.consent_evidence
            WHERE company_id = ? AND recipient_id = ? AND list_id = ?
              AND channel = ? AND purpose = ?
              AND destination_key_version = ? AND destination_key = decode(?, 'hex')
            SQL, [
                $key['company_id'], $key['recipient_id'], $key['list_id'],
                $channel, $purpose, $destinationKeyVersion, $destHex,
            ], false) ?? 1);

        $row = $db->selectOne(<<<'SQL'
            INSERT INTO sales.consent_evidence (
                company_id, recipient_id, destination_key, destination_key_version,
                list_id, channel, purpose, policy_version, evidence_ref,
                action, revision, effective_at, operation_id
            )
            VALUES (
                ?, ?, decode(?, 'hex'), ?,
                ?, ?, ?, ?, ?,
                ?, ?, COALESCE(?::timestamptz, pg_catalog.clock_timestamp()), ?
            )
            RETURNING id, recipient_id, list_id, channel, purpose, policy_version, evidence_ref,
                      action, revision, effective_at, destination_key_version, operation_id, created_at
            SQL, [
                $key['company_id'], $key['recipient_id'], $destHex, $destinationKeyVersion,
                $key['list_id'], $channel, $purpose, $policyVersion, strtolower($evidenceRef),
                $action, $nextRevision, $effectiveAt, strtolower($operationId),
            ]);

        return $this->formatEvidenceRow((array) $row);
    }

    public function latestEvidenceAction(
        Connection $db,
        string $recipientId,
        string $listId,
        string $channel,
        string $purpose,
        string $destinationKeyHex,
        int $destinationKeyVersion = 1,
    ): ?string {
        $key = $this->key($db, $recipientId, $listId);
        if (!preg_match('/\A[0-9a-f]{64}\z/i', $destinationKeyHex)) {
            return null;
        }
        $action = $db->scalar(<<<'SQL'
            SELECT action
            FROM sales.consent_evidence
            WHERE company_id = ? AND recipient_id = ? AND list_id = ?
              AND channel = ? AND purpose = ?
              AND destination_key_version = ? AND destination_key = decode(?, 'hex')
            ORDER BY revision DESC
            LIMIT 1
            SQL, [
                $key['company_id'], $key['recipient_id'], $key['list_id'],
                $channel, $purpose, $destinationKeyVersion, strtolower($destinationKeyHex),
            ], false);

        return is_string($action) ? $action : null;
    }

    public function listEvidence(
        Connection $db,
        string $recipientId,
        string $listId,
        ?string $channel = null,
        ?string $purpose = null,
        ?string $cursor = null,
        int $limit = 50,
    ): array {
        $key = $this->key($db, $recipientId, $listId);
        $limit = max(1, min(100, $limit));
        $sql = <<<'SQL'
            SELECT id, recipient_id, list_id, channel, purpose, policy_version, evidence_ref,
                   action, revision, effective_at, destination_key_version, operation_id, created_at
            FROM sales.consent_evidence
            WHERE company_id = ? AND recipient_id = ? AND list_id = ?
            SQL;
        $bindings = [$key['company_id'], $key['recipient_id'], $key['list_id']];

        if ($channel !== null && $channel !== '') {
            $sql .= ' AND channel = ?';
            $bindings[] = $channel;
        }
        if ($purpose !== null && $purpose !== '') {
            $sql .= ' AND purpose = ?';
            $bindings[] = $purpose;
        }
        if ($cursor !== null && Str::isUuid($cursor)) {
            $sql .= ' AND id < ?';
            $bindings[] = strtolower($cursor);
        }

        $sql .= ' ORDER BY created_at DESC, id DESC LIMIT ?';
        $bindings[] = $limit + 1;

        $rows = $db->select($sql, $bindings);
        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            array_pop($rows);
        }

        $items = array_map(fn (object $r): array => $this->formatEvidenceRow((array) $r), $rows);
        $nextCursor = $hasMore && $items !== [] ? (string) $items[count($items) - 1]['id'] : null;

        return ['items' => $items, 'nextCursor' => $nextCursor];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatEvidenceRow(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'recipientId' => (string) $row['recipient_id'],
            'listId' => (string) $row['list_id'],
            'channel' => (string) $row['channel'],
            'purpose' => (string) $row['purpose'],
            'policyVersion' => (string) $row['policy_version'],
            'evidenceRef' => (string) $row['evidence_ref'],
            'action' => (string) $row['action'],
            'revision' => (int) $row['revision'],
            'effectiveAt' => (string) $row['effective_at'],
            'destinationKeyVersion' => (int) $row['destination_key_version'],
            'operationId' => (string) $row['operation_id'],
        ];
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
