<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\Persistence;

use Closure;
use FlexCrm\Modules\Access\Application\Services\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Application\Services\LeakproofQueryCompiler;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;

/**
 * PostgreSQL 19 repository for anti-oracle Full-Text Search over `access.entity_field_search_index` (`ADR-N19`, `S08`, `S11`).
 *
 * Every search query enforces `AND field_key = ANY(?::text[])` compiled from strictly
 * `ReadOnly` / `ReadWrite` fields via `LeakproofQueryCompiler::buildAntiOracleFtsPredicate()`.
 * Uses positional `?` placeholders exclusively.
 *
 * @phpstan-import-type FlsFieldRule from FieldPolicyEnforcer
 */
final readonly class PgEntityFieldSearchIndexRepository
{
    /** @var list<string> */
    private const array ALLOWED_TS_CONFIGS = ['simple', 'russian', 'english'];

    private const string ENTITY_TYPE_PATTERN = '/\A[a-z][a-z0-9_]{1,31}\.[a-z][a-z0-9_]{1,47}\z/';

    private const string FIELD_KEY_PATTERN = '/\A[a-zA-Z_][a-zA-Z0-9_.-]{0,127}\z/';

    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    /**
     * @param ConnectionInterface|Closure(): ConnectionInterface $database
     */
    public function __construct(
        private ConnectionInterface|Closure $database,
        private LeakproofQueryCompiler $queryCompiler = new LeakproofQueryCompiler(),
    ) {}

    public function upsertFieldVector(
        string $accountId,
        string $companyId,
        string $entityType,
        string $entityId,
        string $fieldKey,
        string $plainText,
        string $tsConfig = 'russian',
    ): void {
        self::assertUuid($accountId, 'accountId');
        self::assertUuid($companyId, 'companyId');
        self::assertUuid($entityId, 'entityId');
        self::assertEntityType($entityType);
        self::assertFieldKey($fieldKey);
        $config = self::normalizeTsConfig($tsConfig);

        $this->connection()->statement(<<<'SQL'
            INSERT INTO access.entity_field_search_index (
                account_id, company_id, entity_type, entity_id, field_key, search_tsv, updated_at
            )
            VALUES (
                ?::uuid,
                ?::uuid,
                ?,
                ?::uuid,
                ?,
                pg_catalog.to_tsvector(?::regconfig, ?),
                pg_catalog.clock_timestamp()
            )
            ON CONFLICT (account_id, company_id, entity_type, entity_id, field_key) DO UPDATE SET
                search_tsv = EXCLUDED.search_tsv,
                updated_at = pg_catalog.clock_timestamp()
            SQL, [$accountId, $companyId, $entityType, $entityId, $fieldKey, $config, $plainText]);
    }

    public function deleteFieldVector(
        string $accountId,
        string $companyId,
        string $entityType,
        string $entityId,
        string $fieldKey,
    ): int {
        self::assertUuid($accountId, 'accountId');
        self::assertUuid($companyId, 'companyId');
        self::assertUuid($entityId, 'entityId');
        self::assertEntityType($entityType);
        self::assertFieldKey($fieldKey);

        return $this->connection()->delete(<<<'SQL'
            DELETE FROM access.entity_field_search_index
             WHERE account_id = ?::uuid
               AND company_id = ?::uuid
               AND entity_type = ?
               AND entity_id = ?::uuid
               AND field_key = ?
            SQL, [$accountId, $companyId, $entityType, $entityId, $fieldKey]);
    }

    public function deleteEntityVectors(
        string $accountId,
        string $companyId,
        string $entityType,
        string $entityId,
    ): int {
        self::assertUuid($accountId, 'accountId');
        self::assertUuid($companyId, 'companyId');
        self::assertUuid($entityId, 'entityId');
        self::assertEntityType($entityType);

        return $this->connection()->delete(<<<'SQL'
            DELETE FROM access.entity_field_search_index
             WHERE account_id = ?::uuid
               AND company_id = ?::uuid
               AND entity_type = ?
               AND entity_id = ?::uuid
            SQL, [$accountId, $companyId, $entityType, $entityId]);
    }

    /**
     * Executes an anti-oracle full-text search restricted strictly to `ReadOnly`/`ReadWrite` fields.
     *
     * Searching by a value stored in a `Hidden` or `Masked` field always returns 0 rows.
     *
     * @param array<string, FlsFieldRule>|ResolvedFieldPolicy $flsPolicy
     * @return list<array{entity_id: string, field_key: string}>
     */
    #[\NoDiscard]
    public function searchEntities(
        string $companyId,
        string $entityType,
        string $queryText,
        array|ResolvedFieldPolicy $flsPolicy,
        int $limit = 50,
        string $tsConfig = 'russian',
    ): array {
        self::assertUuid($companyId, 'companyId');
        self::assertEntityType($entityType);
        if ($limit < 1 || $limit > 500) {
            throw new InvalidArgumentException(sprintf('FTS search limit must be between 1 and 500, got %d.', $limit));
        }

        $trimmedQuery = trim($queryText);
        if ($trimmedQuery === '') {
            return [];
        }

        $fts = $this->queryCompiler->buildAntiOracleFtsPredicate($entityType, $flsPolicy);
        if ($fts['unmasked_readable_fields'] === []) {
            return [];
        }

        $config = self::normalizeTsConfig($tsConfig);

        $rows = $this->connection()->select(<<<'SQL'
            SELECT DISTINCT entity_id, field_key
              FROM access.entity_field_search_index
             WHERE company_id = ?::uuid
               AND entity_type = ?
               AND field_key = ANY(?::text[])
               AND search_tsv @@ pg_catalog.plainto_tsquery(?::regconfig, ?)
             ORDER BY entity_id ASC, field_key ASC
             LIMIT ?
            SQL, [
            $companyId,
            $entityType,
            $fts['pg_array_binding'],
            $config,
            $trimmedQuery,
            $limit,
        ], false);

        $results = [];
        foreach ($rows as $row) {
            if (!is_object($row)) {
                continue;
            }
            $results[] = [
                'entity_id' => (string) ($row->entity_id ?? ''),
                'field_key' => (string) ($row->field_key ?? ''),
            ];
        }

        return $results;
    }

    private function connection(): ConnectionInterface
    {
        return $this->database instanceof Closure ? ($this->database)() : $this->database;
    }

    private static function normalizeTsConfig(string $tsConfig): string
    {
        $normalized = strtolower(trim($tsConfig));
        if (!in_array($normalized, self::ALLOWED_TS_CONFIGS, true)) {
            throw new InvalidArgumentException(sprintf('Unsupported PostgreSQL text search config "%s".', $tsConfig));
        }

        return $normalized;
    }

    private static function assertUuid(string $value, string $label): void
    {
        if (preg_match(self::UUID_PATTERN, $value) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid UUID for %s: "%s".', $label, $value));
        }
    }

    private static function assertEntityType(string $entityType): void
    {
        if (preg_match(self::ENTITY_TYPE_PATTERN, $entityType) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid canonical entity_type "%s".', $entityType));
        }
    }

    private static function assertFieldKey(string $fieldKey): void
    {
        if (preg_match(self::FIELD_KEY_PATTERN, $fieldKey) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid field_key "%s".', $fieldKey));
        }
    }
}
