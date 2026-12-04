<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Persistence\Pg;

use Closure;
use FlexChassis\Kernel\Events\DomainEvent;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Sales\Domain\Contracts\DuplicateFinder;
use FlexCrm\Modules\Sales\Domain\Events\EntityMergedEvent;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Infrastructure\Outbox\SalesOutboxPublisher;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;

/**
 * PostgreSQL 19 repository for duplicate detection, strict ascending-UUID `FOR NO KEY UPDATE` locking,
 * and `sales.merge_redirects` persistence.
 */
final readonly class PgDuplicateFinder implements DuplicateFinder
{
    /** @var Closure(): ConnectionInterface */
    private Closure $connection;

    /**
     * @param ConnectionInterface|(Closure(): ConnectionInterface) $connection
     */
    public function __construct(
        ConnectionInterface|Closure $connection,
        private ?SalesOutboxPublisher $outbox = null,
    ) {
        $this->connection = $connection instanceof Closure
            ? $connection
            : static fn (): ConnectionInterface => $connection;
    }

    public function findDuplicates(
        string $companyId,
        string $entityKind,
        ?string $inn = null,
        ?string $email = null,
        ?string $phone = null,
        ?string $query = null,
        int $limit = 20,
    ): array {
        $db = ($this->connection)();
        $table = self::tableForKind($entityKind);
        $clauses = ['company_id = ?', 'archived_at IS NULL'];
        $params = [$companyId];
        $orClauses = [];

        if ($entityKind === 'company' && $inn !== null && trim($inn) !== '') {
            $orClauses[] = 'inn = ?';
            $params[] = trim($inn);
        }
        if ($entityKind === 'contact' && $email !== null && trim($email) !== '') {
            $orClauses[] = 'email_norm = ?';
            $params[] = strtolower(trim($email));
        }
        if ($entityKind === 'contact' && $phone !== null && trim($phone) !== '') {
            $orClauses[] = 'phone_e164 = ?';
            $params[] = trim($phone);
        }
        if ($query !== null && trim($query) !== '') {
            $col = $entityKind === 'company' ? 'title' : 'full_name';
            $orClauses[] = "{$col} ILIKE ?";
            $params[] = '%'.str_replace(['%', '_'], ['\\%', '\\_'], trim($query)).'%';
        }

        if ($orClauses !== []) {
            $clauses[] = '('.implode(' OR ', $orClauses).')';
        }

        $params[] = max(1, min(50, $limit));
        $sql = "SELECT * FROM {$table} WHERE ".implode(' AND ', $clauses).' ORDER BY id ASC LIMIT ?';
        $rows = $db->select($sql, $params, false);

        return array_map(static fn (object $r): array => (array) $r, $rows);
    }

    public function lockPairForMerge(
        string $companyId,
        string $entityKind,
        string $sourceId,
        string $targetId,
    ): array {
        $table = self::tableForKind($entityKind);
        [$firstId, $secondId] = strcmp(strtolower($sourceId), strtolower($targetId)) <= 0
            ? [$sourceId, $targetId]
            : [$targetId, $sourceId];

        $rows = ($this->connection)()->select(
            <<<SQL
            SELECT * FROM {$table}
            WHERE company_id = ?
              AND id IN (CAST(? AS uuid), CAST(? AS uuid))
            ORDER BY id ASC
            FOR NO KEY UPDATE
            SQL,
            [$companyId, $firstId, $secondId],
            false,
        );

        $locked = [];
        foreach ($rows as $row) {
            $arr = (array) $row;
            $locked[(string) $arr['id']] = $arr;
        }

        return $locked;
    }

    public function recordMergeRedirectAndArchiveSource(
        string $companyId,
        string $entityKind,
        string $sourceId,
        string $targetId,
        string $mergeOperationId,
        string $actorUserId,
        DomainEvent $event,
        OperationContext $ctx,
    ): array {
        $db = ($this->connection)();
        $table = self::tableForKind($entityKind);
        $redirectId = UuidV7::generate();

        $db->selectOne(
            <<<'SQL'
            INSERT INTO sales.merge_redirects (
                id, company_id, entity_kind, source_id, target_id, merge_operation_id, merged_by_actor_id
            )
            VALUES (
                CAST(? AS uuid), CAST(? AS uuid), ?, CAST(? AS uuid), CAST(? AS uuid), CAST(? AS uuid), CAST(? AS uuid)
            )
            ON CONFLICT (company_id, entity_kind, source_id) DO NOTHING
            RETURNING id
            SQL,
            [$redirectId, $companyId, $entityKind, $sourceId, $targetId, $mergeOperationId, $actorUserId],
            false,
        );

        $db->update(
            "UPDATE {$table} SET merged_into_id = CAST(? AS uuid), archived_at = pg_catalog.clock_timestamp(), updated_at = pg_catalog.clock_timestamp(), version = version + 1 WHERE company_id = ? AND id = ?",
            [$targetId, $companyId, $sourceId],
        );

        $targetUpdated = $db->selectOne(
            "UPDATE {$table} SET version = version + 1, updated_at = pg_catalog.clock_timestamp() WHERE company_id = ? AND id = ? RETURNING version",
            [$companyId, $targetId],
            false,
        );
        if ($targetUpdated === null) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'sales.merge_target_missing',
                detail: 'Surviving counterparty could not be updated during merge.',
            );
        }

        $survivingVersion = (int) ((array) $targetUpdated)['version'];

        if ($this->outbox !== null) {
            $_coreReceipt = $this->outbox->publishDomainEvent(
                event: $event,
                ctx: $ctx,
                eventTypeOverride: EntityMergedEvent::CORE_EVENT_TYPE,
                revision: $survivingVersion,
            );
            $_salesReceipt = $this->outbox->publishDomainEvent(
                event: $event,
                ctx: $ctx,
                eventTypeOverride: EntityMergedEvent::SALES_EVENT_TYPE,
                revision: $survivingVersion,
            );
        }

        return [
            'redirect_id' => $redirectId,
            'surviving_version' => $survivingVersion,
        ];
    }

    private static function tableForKind(string $entityKind): string
    {
        if ($entityKind === 'company') {
            return 'sales.companies';
        }
        if ($entityKind === 'contact') {
            return 'sales.contacts';
        }

        throw SalesProblems::invalidInput('Unsupported counterparty entity_kind.');
    }
}
