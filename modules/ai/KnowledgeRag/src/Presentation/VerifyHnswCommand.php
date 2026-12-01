<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Presentation;

use FlexChassis\Runtime\PostgresIdentity;
use FlexCrm\Modules\KnowledgeRag\Infrastructure\Database\AnnQuery;
use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;
use Throwable;

final class VerifyHnswCommand extends Command
{
    protected $signature = 'knowkit:pgvector:verify-hnsw {--json} {--tenant-ulid=}';
    protected $description = 'Check persistent HNSW plans and forced KnowKit RLS on the tenant primary';

    public function handle(DatabaseManager $connections): int
    {
        $tenant = $this->option('tenant-ulid') ?: getenv('KNOWKIT_VERIFY_TENANT_ULID');
        if (!is_string($tenant) || !preg_match('/\A[0-7][0-9A-HJKMNP-TV-Z]{25}\z/', $tenant)) {
            $this->error('Provide the KnowKit tenant ULID for the plan fixture.');

            return self::INVALID;
        }
        $db = $connections->connection('pgsql');
        try {
            PostgresIdentity::verify($db->getPdo(), $db->getDatabaseName(), 'ai_gateway_runtime', restricted: true);
            $result = $db->transaction(static function ($db) use ($tenant): array {
                $db->statement('SET TRANSACTION READ ONLY');
                $db->statement("SET LOCAL statement_timeout = '5s'");
                $db->selectOne("SELECT set_config('flexcrm.knowkit_tenant_ulid', ?, true)", [$tenant], false);
                AnnQuery::configure($db);
                $rls = $db->scalar(<<<'SQL'
                    SELECT count(*) = 64 AND bool_and(relrowsecurity AND relforcerowsecurity)
                    FROM pg_class WHERE relnamespace = 'ai_knk'::regnamespace AND relkind = 'r'
                    SQL, [], false) === true;
                $settings = $db->scalar(<<<'SQL'
                    SELECT current_setting('hnsw.iterative_scan') = 'relaxed_order'
                      AND current_setting('hnsw.max_scan_tuples') = '20000'
                      AND current_setting('hnsw.scan_mem_multiplier')::numeric = 2
                    SQL, [], false) === true;
                // Qualify each HNSW path even on a small fixture where an exact sort costs less.
                $db->unprepared('SET LOCAL enable_seqscan = off; SET LOCAL enable_bitmapscan = off; SET LOCAL enable_sort = off');
                $vector = '['.implode(',', [1, ...array_fill(0, 1023, 0)]).']';
                $checks = [];
                foreach (['halfvec' => false, 'bit' => true] as $index => $binary) {
                    [$table, $order, $bindings] = AnnQuery::plan('', $vector, $binary);
                    $plan = $db->select("EXPLAIN (ANALYZE, BUFFERS) SELECT chunk_id FROM ai_knk.{$table} v ORDER BY {$order} LIMIT 40", $bindings, false);
                    $lines = implode("\n", array_map(static fn ($row): string => $row->{'QUERY PLAN'}, $plan));
                    $count = $db->scalar("SELECT count(*) FROM (SELECT 1 FROM ai_knk.{$table} LIMIT 40) AS visible", [], false);
                    $hits = $db->select("SELECT chunk_id FROM ai_knk.{$table} v ORDER BY {$order} LIMIT 40", $bindings, false);
                    $checks['persistent_'.$index.'_hnsw'] = count($hits) > 0 && count($hits) === (int) $count
                        && str_contains($lines, 'Index Scan using idx_knk_vec_'.$index.'_1024_hnsw');
                }
                $temp = $db->scalar(<<<'SQL'
                    SELECT count(*) FROM pg_class c JOIN pg_am a ON a.oid = c.relam
                    WHERE c.relkind = 'i' AND a.amname = 'hnsw' AND c.relpersistence = 't'
                    SQL, [], false);

                return $checks + ['forced_rls' => $rls, 'iterative_scan_verified' => $settings, 'temp_hnsw_builds' => (int) $temp];
            });
        } catch (Throwable) {
            $this->error('Could not verify HNSW under the AI runtime role.');

            return self::FAILURE;
        }
        $this->line(json_encode($result, JSON_THROW_ON_ERROR | ($this->option('json') ? 0 : JSON_PRETTY_PRINT)));

        return in_array(false, $result, true) || $result['temp_hnsw_builds'] !== 0 ? self::FAILURE : self::SUCCESS;
    }
}
