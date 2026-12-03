<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Infrastructure\Persistence;

use Closure;
use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Database\TransactionState;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SavedViewShareRepository;
use FlexCrm\Modules\SavedViews\Domain\Entities\SavedViewShare;
use FlexCrm\Modules\SavedViews\Domain\ValueObjects\ShareTargetKind;
use Illuminate\Database\ConnectionInterface;

/**
 * PostgreSQL 19 repository for `views.saved_view_shares`.
 */
final readonly class PgSavedViewShareRepository implements SavedViewShareRepository
{
    /**
     * @param ConnectionInterface|(Closure(): ConnectionInterface) $db
     * @param (Closure(): ?ScopeContext)|null $scopeResolver
     */
    public function __construct(
        private ConnectionInterface|Closure $db,
        private ?Closure $scopeResolver = null,
    ) {}

    public function findByViewId(string $savedViewId): array
    {
        $conn = $this->resolveConnection();
        $scopeCtx = $this->scopeResolver !== null ? ($this->scopeResolver)() : null;

        $sql = <<<'SQL'
            SELECT id, saved_view_id, company_id, target_kind, target_ref, can_edit
              FROM views.saved_view_shares
             WHERE saved_view_id = ?::uuid
             ORDER BY id ASC
            SQL;

        $rows = ($scopeCtx instanceof ScopeContext && ! TransactionState::isOpen($conn))
            ? TenantSqlTransaction::readOnly(
                $conn,
                $scopeCtx,
                static fn (ConnectionInterface $txDb): array => $txDb->select($sql, [$savedViewId], false),
            )
            : $conn->select($sql, [$savedViewId], false);

        $shares = [];
        foreach ($rows as $row) {
            $data = is_object($row) ? get_object_vars($row) : (is_array($row) ? $row : null);
            if ($data === null) {
                continue;
            }
            $kind = ShareTargetKind::tryFrom((string) ($data['target_kind'] ?? ''));
            if ($kind === null) {
                continue;
            }
            $shares[] = new SavedViewShare(
                id: (string) $data['id'],
                savedViewId: (string) $data['saved_view_id'],
                companyId: (string) $data['company_id'],
                targetKind: $kind,
                targetRef: (string) $data['target_ref'],
                canEdit: (bool) ($data['can_edit'] ?? false),
            );
        }

        return $shares;
    }

    public function replaceShares(string $savedViewId, string $companyId, array $shares): array
    {
        $conn = $this->resolveConnection();
        $scopeCtx = $this->scopeResolver !== null ? ($this->scopeResolver)() : null;

        $work = static function (ConnectionInterface $db) use ($savedViewId, $companyId, $shares): array {
            $db->delete(
                'DELETE FROM views.saved_view_shares WHERE saved_view_id = ?::uuid AND company_id = ?::uuid',
                [$savedViewId, $companyId],
            );

            foreach ($shares as $share) {
                $db->statement(
                    <<<'SQL'
                    INSERT INTO views.saved_view_shares (
                        id, saved_view_id, company_id, target_kind, target_ref, can_edit
                    ) VALUES (?::uuid, ?::uuid, ?::uuid, ?, ?, ?)
                    ON CONFLICT (saved_view_id, target_kind, target_ref)
                    DO UPDATE SET can_edit = EXCLUDED.can_edit
                    SQL,
                    [
                        $share->id,
                        $savedViewId,
                        $companyId,
                        $share->targetKind->value,
                        $share->targetRef,
                        $share->canEdit,
                    ],
                );
            }

            return $shares;
        };

        if ($scopeCtx instanceof ScopeContext && ! TransactionState::isOpen($conn)) {
            return TenantSqlTransaction::run($conn, $scopeCtx, $work);
        }

        return $work($conn);
    }

    private function resolveConnection(): ConnectionInterface
    {
        return $this->db instanceof Closure ? ($this->db)() : $this->db;
    }
}
