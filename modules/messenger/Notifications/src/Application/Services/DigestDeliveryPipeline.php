<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Services;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexCrm\Modules\Notifications\Application\Ports\Notifications;
use FlexCrm\Modules\Notifications\Contracts\DigestMailer;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * 3-phase crash-safe S04/S05/S06 email digest delivery pipeline:
 * - TX1: scrubs revoked subscriptions and persists `ntf_email_intents` (`leased` or `suppressed_empty`).
 * - Phase 2: invokes `DigestMailer::deliver()` strictly outside open DB transactions (`assertIdle()`).
 * - TX2: compares-and-swaps `leased -> sent` and stamps `emailed_at`, or retains `uncertain` on transport failure.
 */
final readonly class DigestDeliveryPipeline
{
    public const string INTENTS_DDL = <<<'SQL'
        CREATE TABLE IF NOT EXISTS notifications.ntf_email_intents (
            id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
            account_id uuid NOT NULL,
            recipient_id uuid NOT NULL,
            item_ids jsonb NOT NULL,
            state text NOT NULL DEFAULT 'pending'
                CHECK (state IN ('pending', 'leased', 'sent', 'suppressed_empty', 'uncertain')),
            lease_token uuid,
            created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
            updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp()
        );
        SQL;

    public function __construct(
        private DatabaseManager $database,
        private Notifications $notifications,
        private DigestMailer $mailer,
        private ConnectionHygiene $hygiene,
    ) {}

    /** @return array{state: string, emailed: int} */
    public function run(ScopeContext $scope): array
    {
        $db = $this->database->connection('pgsql');
        $due = $this->notifications->dueDigest($scope);
        if ($due === []) {
            return ['state' => 'empty', 'emailed' => 0];
        }

        $recipientId = (string) $due[0]->recipient_id;
        $intentId = Uuid::uuid7()->toString();
        $leaseToken = Uuid::uuid7()->toString();

        $filtered = $db->transaction(function () use ($db, $scope, $due, $recipientId, $intentId, $leaseToken): array {
            $revokedIds = $this->revokedEntityIds($db, $recipientId);
            $kept = array_values(array_filter(
                $due,
                static fn (object $item): bool => !in_array((string) ($item->entity_id ?? ''), $revokedIds, true),
            ));

            if ($kept === []) {
                $db->insert(<<<'SQL'
                    INSERT INTO notifications.ntf_email_intents (id, account_id, recipient_id, item_ids, state)
                    VALUES (?, ?, ?, '[]'::jsonb, 'suppressed_empty')
                    SQL, [$intentId, $scope->accountId, $recipientId]);

                return [];
            }

            $db->insert(<<<'SQL'
                INSERT INTO notifications.ntf_email_intents (id, account_id, recipient_id, item_ids, state, lease_token)
                VALUES (?, ?, ?, ?::jsonb, 'leased', ?)
                SQL, [
                $intentId,
                $scope->accountId,
                $recipientId,
                json_encode(array_column($kept, 'id'), JSON_THROW_ON_ERROR),
                $leaseToken,
            ]);

            return $kept;
        });

        if ($filtered === []) {
            return ['state' => 'suppressed_empty', 'emailed' => 0];
        }

        $this->hygiene->assertIdle();

        try {
            $this->mailer->deliver($scope->accountId, $recipientId, $filtered);
        } catch (Throwable) {
            $db->transaction(static function () use ($db, $intentId, $leaseToken): void {
                $db->update(<<<'SQL'
                    UPDATE notifications.ntf_email_intents
                    SET state = 'uncertain', lease_token = NULL, updated_at = pg_catalog.clock_timestamp()
                    WHERE id = ? AND state = 'leased' AND lease_token = ?
                    SQL, [$intentId, $leaseToken]);
            });

            return ['state' => 'uncertain', 'emailed' => 0];
        }

        $settled = $db->transaction(static function () use ($db, $intentId, $leaseToken): bool {
            return $db->update(<<<'SQL'
                UPDATE notifications.ntf_email_intents
                SET state = 'sent', lease_token = NULL, updated_at = pg_catalog.clock_timestamp()
                WHERE id = ? AND state = 'leased' AND lease_token = ?
                SQL, [$intentId, $leaseToken]) === 1;
        });

        $emailed = $settled ? $this->notifications->markEmailed($scope, $filtered) : 0;

        return ['state' => $settled ? 'sent' : 'uncertain', 'emailed' => $emailed];
    }

    /** @return list<string> */
    private function revokedEntityIds(ConnectionInterface $db, string $recipientId): array
    {
        $rows = $db->select(<<<'SQL'
            SELECT DISTINCT s.chatom_channel_id::text AS id
            FROM messenger.msg_entity_subscriptions s
            WHERE s.user_id = ? AND s.is_revoked = true
            SQL, [$recipientId]);

        return array_map(static fn (object $row): string => (string) $row->id, $rows);
    }
}
