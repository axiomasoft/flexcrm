<?php

declare(strict_types=1);

use FlexCrm\Modules\AgentRuntime\Infrastructure\Database\TenantAiSchemaMigration;

return new class extends TenantAiSchemaMigration
{
    public function up(): void
    {
        $db = $this->enter('ai');
        $db->unprepared(<<<'SQL'
            CREATE TABLE ai.ai_catalog_mounts (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                catalog_code varchar(64) NOT NULL,
                remote_catalog_tenant_ulid char(26) COLLATE "C" NOT NULL,
                remote_catalog_kb_ulid char(26) COLLATE "C" NOT NULL,
                pinned_snapshot_ulid char(26) COLLATE "C" NOT NULL,
                manifest_digest char(64) NOT NULL CHECK (manifest_digest ~ '^[0-9a-f]{64}$'),
                tariff_feature_key varchar(64) NOT NULL,
                max_disclosure_mode text NOT NULL CHECK (max_disclosure_mode IN ('citation', 'snippet')),
                state text NOT NULL CHECK (state IN ('active', 'revoked')),
                mounted_at timestamptz NOT NULL DEFAULT pg_catalog.now(),
                revoked_at timestamptz,
                UNIQUE (company_id, catalog_code),
                CHECK ((state = 'revoked') = (revoked_at IS NOT NULL))
            );
            SQL);
        $scope = <<<'SQL'
            (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
            AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
            SQL;
        $this->protect($db, 'ai.ai_catalog_mounts', $scope, 'SELECT, INSERT, UPDATE');
        $db->unprepared('RESET ROLE');
    }

    public function down(): void
    {
        $this->enter('ai', rollback: true)->unprepared('DROP TABLE ai.ai_catalog_mounts; RESET ROLE');
    }
};
