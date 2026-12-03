<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\Persistence;

use Closure;
use FlexCrm\Modules\Access\Domain\Contracts\ActiveRoleSessionRepository;
use Illuminate\Database\ConnectionInterface;
use RuntimeException;

/**
 * PostgreSQL 19 repository for `access.acc_active_role_sessions` enforcing SingleActiveRole (`|active_roles| <= 1`) (`ADR-N18`, `S08`).
 * Uses positional `?` placeholders exclusively.
 *
 * @phpstan-import-type ActiveRoleSessionRecord from ActiveRoleSessionRepository
 */
final readonly class PgActiveRoleSessionRepository implements ActiveRoleSessionRepository
{
    /**
     * @param ConnectionInterface|Closure(): ConnectionInterface $database
     */
    public function __construct(
        private ConnectionInterface|Closure $database,
    ) {}

    public function findBySession(string $accountId, string $sessionId): ?array
    {
        $row = $this->connection()->selectOne(<<<'SQL'
            SELECT account_id, session_id, user_id, active_role_id, fallback_role_id,
                   active_assignment_id, bound_company_id, role_epoch, updated_at
              FROM access.acc_active_role_sessions
             WHERE account_id = ?::uuid AND session_id = ?::uuid
            SQL, [$accountId, $sessionId], false);

        return $row === null ? null : $this->hydrateSession($row);
    }

    public function findActiveForUser(string $accountId, string $userId): array
    {
        $rows = $this->connection()->select(<<<'SQL'
            SELECT account_id, session_id, user_id, active_role_id, fallback_role_id,
                   active_assignment_id, bound_company_id, role_epoch, updated_at
              FROM access.acc_active_role_sessions
             WHERE account_id = ?::uuid AND user_id = ?::uuid AND active_role_id IS NOT NULL
             ORDER BY updated_at DESC
            SQL, [$accountId, $userId], false);

        return array_values(array_map($this->hydrateSession(...), $rows));
    }

    public function upsertSession(array $session): void
    {
        $this->connection()->statement(<<<'SQL'
            INSERT INTO access.acc_active_role_sessions (
                account_id, session_id, user_id, active_role_id, fallback_role_id,
                active_assignment_id, bound_company_id, role_epoch, updated_at
            ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid,
                ?::uuid, ?::uuid, ?, pg_catalog.clock_timestamp()
            )
            ON CONFLICT (account_id, session_id) DO UPDATE SET
                user_id = EXCLUDED.user_id,
                active_role_id = EXCLUDED.active_role_id,
                fallback_role_id = EXCLUDED.fallback_role_id,
                active_assignment_id = EXCLUDED.active_assignment_id,
                bound_company_id = EXCLUDED.bound_company_id,
                role_epoch = GREATEST(access.acc_active_role_sessions.role_epoch, EXCLUDED.role_epoch),
                updated_at = pg_catalog.clock_timestamp()
            SQL, [
            $session['account_id'],
            $session['session_id'],
            $session['user_id'],
            $session['active_role_id'],
            $session['fallback_role_id'],
            $session['active_assignment_id'],
            $session['bound_company_id'],
            $session['role_epoch'],
        ]);
    }

    public function switchActiveRole(
        string $accountId,
        string $sessionId,
        string $userId,
        string $activeRoleId,
        ?string $activeAssignmentId,
        ?string $boundCompanyId,
    ): array {
        $db = $this->connection();

        $row = $db->selectOne(<<<'SQL'
            INSERT INTO access.acc_active_role_sessions (
                account_id, session_id, user_id, active_role_id, fallback_role_id,
                active_assignment_id, bound_company_id, role_epoch, updated_at
            ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?::uuid, NULL,
                ?::uuid, ?::uuid, 1, pg_catalog.clock_timestamp()
            )
            ON CONFLICT (account_id, session_id) DO UPDATE SET
                user_id = EXCLUDED.user_id,
                active_role_id = EXCLUDED.active_role_id,
                active_assignment_id = EXCLUDED.active_assignment_id,
                bound_company_id = EXCLUDED.bound_company_id,
                role_epoch = access.acc_active_role_sessions.role_epoch + 1,
                updated_at = pg_catalog.clock_timestamp()
            RETURNING account_id, session_id, user_id, active_role_id, fallback_role_id,
                      active_assignment_id, bound_company_id, role_epoch, updated_at
            SQL, [
            $accountId,
            $sessionId,
            $userId,
            $activeRoleId,
            $activeAssignmentId,
            $boundCompanyId,
        ], false);

        if ($row === null) {
            throw new RuntimeException('Failed to persist active role switch.');
        }

        // Synchronize subject role_epoch monotonically within the same transaction.
        $db->statement(<<<'SQL'
            INSERT INTO access.acc_subject_epochs (account_id, actor_id, rev_epoch, role_epoch, app_seat_epoch, updated_at)
            VALUES (?::uuid, ?::uuid, 1, ?, 1, pg_catalog.clock_timestamp())
            ON CONFLICT (account_id, actor_id) DO UPDATE SET
                role_epoch = GREATEST(access.acc_subject_epochs.role_epoch + 1, EXCLUDED.role_epoch),
                updated_at = pg_catalog.clock_timestamp()
            SQL, [$accountId, $userId, (int) $row->role_epoch]);

        return $this->hydrateSession($row);
    }

    public function invalidateForRole(string $accountId, string $roleId): int
    {
        return $this->connection()->update(<<<'SQL'
            UPDATE access.acc_active_role_sessions
               SET active_role_id = fallback_role_id,
                   active_assignment_id = NULL,
                   role_epoch = role_epoch + 1,
                   updated_at = pg_catalog.clock_timestamp()
             WHERE account_id = ?::uuid AND active_role_id = ?::uuid
            SQL, [$accountId, $roleId]);
    }

    /**
     * @return ActiveRoleSessionRecord
     */
    private function hydrateSession(object $row): array
    {
        return [
            'account_id' => (string) $row->account_id,
            'session_id' => (string) $row->session_id,
            'user_id' => (string) $row->user_id,
            'active_role_id' => $row->active_role_id === null ? null : (string) $row->active_role_id,
            'fallback_role_id' => $row->fallback_role_id === null ? null : (string) $row->fallback_role_id,
            'active_assignment_id' => $row->active_assignment_id === null ? null : (string) $row->active_assignment_id,
            'bound_company_id' => $row->bound_company_id === null ? null : (string) $row->bound_company_id,
            'role_epoch' => (int) $row->role_epoch,
            'updated_at' => (string) ($row->updated_at ?? ''),
        ];
    }

    private function connection(): ConnectionInterface
    {
        return $this->database instanceof Closure ? ($this->database)() : $this->database;
    }
}
