<?php

declare(strict_types=1);


use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

return new class extends FlexTenantMigration
{
    public function cell(): string
    {
        return 'crm';
    }

    public function ddlPhase(): string
    {
        return 'expand';
    }

    protected function ownerRole(): string
    {
        return 'crm_core_owner';
    }

    protected function targetSchema(): string
    {
        return 'org';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE org.mod_modules
                ADD COLUMN id uuid NOT NULL DEFAULT uuidv7() UNIQUE,
                ADD COLUMN schema_version varchar(64),
                ADD COLUMN edition varchar(16) NOT NULL DEFAULT 'standard',
                ADD COLUMN enabled_at timestamptz,
                ADD COLUMN disabled_at timestamptz,
                ADD COLUMN disable_reason varchar(16),
                ADD COLUMN config jsonb NOT NULL DEFAULT '{}',
                ADD COLUMN created_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP;

            ALTER TABLE org.mod_records RENAME COLUMN record_key TO reference;
            ALTER TABLE org.mod_records ADD COLUMN updated_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP;
            ALTER TABLE org.mod_lifecycle_log RENAME COLUMN action TO operation;
            ALTER TABLE org.mod_lifecycle_log RENAME COLUMN details_json TO details;
            ALTER TABLE org.mod_lifecycle_log
                ADD COLUMN from_state varchar(16),
                ADD COLUMN to_state varchar(16),
                ADD COLUMN status varchar(16) NOT NULL DEFAULT 'success',
                ADD COLUMN actor_type varchar(64) NOT NULL DEFAULT 'system',
                ADD COLUMN updated_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE org.mod_lifecycle_log
                DROP COLUMN updated_at, DROP COLUMN actor_type, DROP COLUMN status,
                DROP COLUMN to_state, DROP COLUMN from_state;
            ALTER TABLE org.mod_lifecycle_log RENAME COLUMN details TO details_json;
            ALTER TABLE org.mod_lifecycle_log RENAME COLUMN operation TO action;
            ALTER TABLE org.mod_records DROP COLUMN updated_at;
            ALTER TABLE org.mod_records RENAME COLUMN reference TO record_key;
            ALTER TABLE org.mod_modules
                DROP COLUMN created_at, DROP COLUMN config, DROP COLUMN disable_reason,
                DROP COLUMN disabled_at, DROP COLUMN enabled_at, DROP COLUMN edition,
                DROP COLUMN schema_version, DROP COLUMN id;
            SQL);
    }
};
