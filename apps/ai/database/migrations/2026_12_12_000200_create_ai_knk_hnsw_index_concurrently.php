<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

/**
 * Non-transactional direct-connection HNSW index creation (`halfvec_cosine_ops`, `m=16`, `ef_construction=128`)
 * using `CREATE INDEX CONCURRENTLY` (`S07`/`S09`/`S18`).
 */
return new class extends FlexTenantMigration
{
    public $withinTransaction = false;

    public function cell(): string
    {
        return 'ai';
    }

    public function ddlPhase(): string
    {
        return 'expand';
    }

    protected function ownerRole(): string
    {
        return 'ai_gateway_owner';
    }

    protected function targetSchema(): string
    {
        return 'ai_knk';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared("SET search_path = pg_catalog, ai_knk, ext, pg_temp; SET lock_timeout = '2s'");
        $db->unprepared(<<<'SQL'
            CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_knk_chunks_hnsw
                ON ai_knk.knk_chunks
                USING hnsw (embedding ext.halfvec_cosine_ops)
                WITH (m = 16, ef_construction = 128);
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared("SET search_path = pg_catalog, ai_knk, ext, pg_temp; SET lock_timeout = '2s'");
        $db->unprepared('DROP INDEX CONCURRENTLY IF EXISTS ai_knk.idx_knk_chunks_hnsw;');
    }
};
