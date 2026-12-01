<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Infrastructure\Database;

use Closure;
use FlexChassis\Runtime\PostgresIdentity;
use FlexCrm\Modules\McpHub\Contracts\McpCallContext;
use Illuminate\Database\{ConnectionInterface, DatabaseManager, PostgresConnection};
use RuntimeException;
use stdClass;

final readonly class CatalogMounts
{
    public function __construct(private RagDatabase $tenant, private DatabaseManager $connections) {}

    /** @return list<stdClass> */
    public function active(McpCallContext $context, ?string $code): array
    {
        if ($context->principal->features === []) {
            return [];
        }

        return $this->tenant->run($context, static fn (ConnectionInterface $db): array => $db->select(
            "SELECT * FROM ai.ai_catalog_mounts WHERE state = 'active'
                AND tariff_feature_key IN (SELECT jsonb_array_elements_text(?::jsonb))
                AND (?::text IS NULL OR catalog_code = ?) ORDER BY catalog_code LIMIT 25",
            [json_encode($context->principal->features, JSON_THROW_ON_ERROR), $code, $code], false,
        ));
    }

    public function verified(McpCallContext $context, stdClass $mount, Closure $work): mixed
    {
        $db = $this->connections->connection('flexcrm_catalogs_ro');
        if (!$db instanceof PostgresConnection || $db->transactionLevel() !== 0
            || $context->deadline->remainingMs() < 1) {
            throw new RuntimeException('Catalog read connection is unavailable.');
        }
        PostgresIdentity::verify($db->getPdo(), 'flexcrm_catalogs', 'catalog_ro_runtime', restricted: true);

        return $db->transaction(static function (ConnectionInterface $db) use ($context, $mount, $work): mixed {
            $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
            $db->selectOne("SELECT set_config('statement_timeout', ?::text, true)", [min(2000, max(1, $context->deadline->remainingMs()))], false);
            $db->selectOne("SELECT set_config('flexcrm.knowkit_tenant_ulid', ?::text, true)", [$mount->remote_catalog_tenant_ulid], false);
            $verified = $db->selectOne(<<<'SQL'
                SELECT 1 FROM knk_cat.publication_snapshots p JOIN knk_cat.tenants t ON t.id = p.tenant_id
                WHERE p.tenant_id = ? AND p.kb_id = ? AND p.id = ? AND p.manifest_digest = ?
                    AND p.sealed AND t.isolation_kind = 'shared_catalog_readonly' AND t.serving_state = 'ready'
                SQL, [$mount->remote_catalog_tenant_ulid, $mount->remote_catalog_kb_ulid,
                    $mount->pinned_snapshot_ulid, $mount->manifest_digest], false);

            return $verified === null ? null : $work($db);
        });
    }
}
