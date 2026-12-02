<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Omnichannel;

use Closure;
use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Runtime\ConnectionHygiene;
use FlexCrm\Modules\Messenger\Application\Services\Omnichannel\ExternalMessageGuard;
use Illuminate\Database\ConnectionInterface;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * 4-barrier Whisper isolation + crash-safe S04/S05/S06 omnichannel egress worker.
 */
final readonly class OmnichannelEgressWorker
{
    public const string BARRIERS_DDL = <<<'SQL'
        CREATE OR REPLACE FUNCTION messenger.trg_forbid_message_visibility_mutation()
        RETURNS trigger
        LANGUAGE plpgsql
        AS $$
        BEGIN
            IF NEW.message_visibility IS DISTINCT FROM OLD.message_visibility THEN
                RAISE EXCEPTION 'Message visibility is immutable after insert'
                    USING ERRCODE = '42501';
            END IF;
            RETURN NEW;
        END;
        $$;

        CREATE TABLE IF NOT EXISTS messenger.msg_messages (
            company_id uuid NOT NULL,
            id uuid NOT NULL,
            channel_id uuid NOT NULL,
            message_visibility text NOT NULL CHECK (message_visibility IN ('internal_team', 'internal_whisper', 'external_client')),
            body text NOT NULL DEFAULT '',
            created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
            PRIMARY KEY (company_id, id),
            UNIQUE (company_id, id, message_visibility)
        );

        DROP TRIGGER IF EXISTS trg_forbid_message_visibility_mutation ON messenger.msg_messages;
        CREATE TRIGGER trg_forbid_message_visibility_mutation
            BEFORE UPDATE ON messenger.msg_messages
            FOR EACH ROW
            EXECUTE FUNCTION messenger.trg_forbid_message_visibility_mutation();

        CREATE TABLE IF NOT EXISTS messenger.msg_omnichannel_egress_intents (
            id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
            company_id uuid NOT NULL,
            message_id uuid NOT NULL,
            message_visibility text NOT NULL DEFAULT 'external_client'
                CHECK (message_visibility = 'external_client'),
            payload_json jsonb NOT NULL,
            state text NOT NULL DEFAULT 'pending'
                CHECK (state IN ('pending', 'submitting', 'sent', 'uncertain', 'dead_letter')),
            attempts integer NOT NULL DEFAULT 0 CHECK (attempts >= 0),
            lease_token uuid,
            lease_expires_at timestamptz,
            created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
            updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
            CHECK ((state = 'submitting' AND lease_token IS NOT NULL AND lease_expires_at IS NOT NULL)
                OR (state <> 'submitting' AND lease_token IS NULL AND lease_expires_at IS NULL)),
            FOREIGN KEY (company_id, message_id, message_visibility)
                REFERENCES messenger.msg_messages (company_id, id, message_visibility)
                ON DELETE RESTRICT
        );
        SQL;

    public function __construct(
        private ExternalMessageGuard $guard,
        private ConnectionHygiene $hygiene,
    ) {}

    public function installBarriers(ConnectionInterface $db): void
    {
        $db->unprepared(self::BARRIERS_DDL);
    }

    /**
     * Runs one crash-safe egress cycle:
     * TX1 claims `pending -> submitting` (`SKIP LOCKED`), expires stale `submitting -> uncertain`.
     * Phase 2 runs remote delivery strictly outside any DB TX (`assertIdle()`).
     * TX2 settles `submitting -> sent | uncertain | dead_letter` fenced on `lease_token`.
     *
     * @param Closure(object): void $deliver
     */
    public function processNext(ConnectionInterface $db, Closure $deliver): ?string
    {
        // First transition expired submitting leases strictly to uncertain (S06: never reset to pending).
        $db->transaction(static function () use ($db): void {
            $db->update(<<<'SQL'
                UPDATE messenger.msg_omnichannel_egress_intents
                SET state = 'uncertain', lease_token = NULL, lease_expires_at = NULL,
                    updated_at = pg_catalog.clock_timestamp()
                WHERE state = 'submitting' AND lease_expires_at <= pg_catalog.clock_timestamp()
                SQL);
        });

        $leaseToken = Uuid::uuid7()->toString();
        $claimed = $db->transaction(static function () use ($db, $leaseToken): ?object {
            return $db->selectOne(<<<'SQL'
                WITH candidate AS (
                    SELECT id
                    FROM messenger.msg_omnichannel_egress_intents
                    WHERE state = 'pending'
                    ORDER BY id ASC
                    LIMIT 1
                    FOR UPDATE SKIP LOCKED
                )
                UPDATE messenger.msg_omnichannel_egress_intents AS i
                SET state = 'submitting',
                    lease_token = ?,
                    lease_expires_at = pg_catalog.clock_timestamp() + interval '60 seconds',
                    attempts = i.attempts + 1,
                    updated_at = pg_catalog.clock_timestamp()
                FROM candidate
                WHERE i.id = candidate.id
                RETURNING i.id, i.company_id, i.message_id, i.message_visibility, i.payload_json
                SQL, [$leaseToken]);
        });

        if ($claimed === null) {
            return null;
        }

        // Barrier 4: verify payload metadata passes ExternalMessageGuard before external delivery.
        $payload = json_decode((string) $claimed->payload_json, true, 16, JSON_THROW_ON_ERROR);
        if (($claimed->message_visibility ?? null) !== 'external_client') {
            $this->finish($db, (string) $claimed->id, $leaseToken, 'dead_letter');
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.omnichannel_egress_forbidden', 'Non-external message blocked at worker boundary.');
        }

        try {
            $this->guard->assertExternal(['metadata' => $payload['metadata'] ?? []]);
            $this->hygiene->assertIdle();
            $deliver($claimed);
            $nextState = 'sent';
        } catch (DomainProblem $problem) {
            $nextState = $problem->httpStatus() >= 500 ? 'uncertain' : 'dead_letter';
        } catch (Throwable) {
            $nextState = 'uncertain';
        }

        $this->finish($db, (string) $claimed->id, $leaseToken, $nextState);

        return $nextState;
    }

    private function finish(ConnectionInterface $db, string $id, string $leaseToken, string $state): void
    {
        $db->transaction(static function () use ($db, $id, $leaseToken, $state): void {
            $db->update(<<<'SQL'
                UPDATE messenger.msg_omnichannel_egress_intents
                SET state = ?, lease_token = NULL, lease_expires_at = NULL,
                    updated_at = pg_catalog.clock_timestamp()
                WHERE id = ? AND state = 'submitting' AND lease_token = ?
                SQL, [$state, $id, $leaseToken]);
        });
    }
}
