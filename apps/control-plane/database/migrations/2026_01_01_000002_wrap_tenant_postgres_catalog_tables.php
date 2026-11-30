<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\MigrationDownGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'tenant_pg_catalog';

    public function up(): void
    {
        // Consolidated schema of the pinned tenant-postgres 1.0.0 migration set.
        // The package owns the row protocol and supplies UUIDs for its journal entries.
        $db = DB::connection($this->getConnection());
        $db->unprepared(<<<'SQL'
            SET LOCAL lock_timeout = '2s';
            SET LOCAL statement_timeout = '60s';
            SET LOCAL ROLE cp_owner;
            SET LOCAL search_path = pg_catalog, provisioning, pg_temp;

            DO $guard$
            BEGIN
                IF current_setting('server_version_num')::integer / 10000 <> 19 THEN
                    RAISE EXCEPTION 'Tenant PostgreSQL catalog migrations require PostgreSQL 19';
                END IF;
                IF NOT EXISTS (
                    SELECT FROM pg_catalog.pg_namespace
                    WHERE nspname = 'provisioning' AND nspowner = 'cp_owner'::regrole
                ) THEN
                    RAISE EXCEPTION 'The provisioning schema must be owned by cp_owner';
                END IF;
            END;
            $guard$;

            CREATE TABLE provisioning.tenant_pg_clusters (
                id uuid PRIMARY KEY,
                status varchar(255) NOT NULL,
                template_version integer NOT NULL,
                database_count integer NOT NULL DEFAULT 0,
                capacity integer NOT NULL DEFAULT 0
            );

            CREATE TABLE provisioning.tenant_pg_templates (
                id uuid PRIMARY KEY,
                version integer NOT NULL UNIQUE,
                status varchar(255) NOT NULL,
                db_name varchar(63) NOT NULL UNIQUE,
                schema_hash varchar(64)
            );

            CREATE TABLE provisioning.tenant_pg_resources (
                id uuid PRIMARY KEY,
                cluster_id uuid NOT NULL,
                template_version integer NOT NULL,
                status varchar(255) NOT NULL,
                deleted_at timestamp without time zone,
                signup_key varchar(128) CONSTRAINT tenant_pg_resources_signup_key_uq UNIQUE,
                signup_request_digest varchar(64),
                signup_cluster_id uuid,
                signup_template_id uuid,
                updated_at timestamp without time zone,
                resource_ref varchar(128) UNIQUE,
                incarnation varchar(128),
                database_name varchar(63) UNIQUE,
                route_revision varchar(128),
                recovery_generation varchar(128),
                capacity_released boolean NOT NULL DEFAULT false
            );

            CREATE TABLE provisioning.tenant_pg_operations (
                id uuid PRIMARY KEY,
                key_hash varchar(64) NOT NULL UNIQUE,
                intent_digest varchar(64) NOT NULL,
                key_namespace varchar(128) NOT NULL,
                operation_key varchar(128) NOT NULL,
                host_intent_ref varchar(128) NOT NULL,
                resource_id uuid NOT NULL,
                resource_ref varchar(128) NOT NULL,
                incarnation varchar(128) NOT NULL,
                status varchar(16) NOT NULL,
                attempt_generation integer NOT NULL,
                receipt_version integer NOT NULL,
                observed_effect varchar(32) NOT NULL
            );

            CREATE TABLE provisioning.tenant_pg_provision_attempts (
                id uuid PRIMARY KEY,
                key_hash varchar(64) NOT NULL UNIQUE,
                intent_digest varchar(64) NOT NULL,
                key_namespace varchar(128) NOT NULL,
                operation_key varchar(128) NOT NULL,
                host_intent_ref varchar(128) NOT NULL,
                resource_ref varchar(128) NOT NULL,
                incarnation varchar(128) NOT NULL,
                cluster_id uuid NOT NULL,
                template_id uuid NOT NULL,
                template_version integer NOT NULL,
                manifest_hash varchar(64) NOT NULL,
                template_database varchar(63) NOT NULL,
                database_name varchar(63) NOT NULL UNIQUE,
                status varchar(16) NOT NULL,
                attempt_generation integer NOT NULL,
                receipt_version integer NOT NULL,
                observed_effect varchar(32) NOT NULL,
                cancel_requested boolean NOT NULL DEFAULT false
            );

            CREATE TABLE provisioning.tenant_pg_control (
                id integer PRIMARY KEY,
                recovery_generation varchar(128) NOT NULL
            );

            CREATE TABLE provisioning.tenant_pg_lifecycle_operations (
                id uuid PRIMARY KEY,
                key_hash varchar(64) NOT NULL UNIQUE,
                key_namespace varchar(128) NOT NULL,
                operation_key varchar(128) NOT NULL,
                input_digest varchar(64) NOT NULL,
                intent_digest varchar(64) NOT NULL,
                kind varchar(16) NOT NULL,
                purpose_ref varchar(128) NOT NULL,
                resource_ref varchar(128) NOT NULL,
                incarnation varchar(128) NOT NULL,
                cluster_id uuid NOT NULL,
                database_name varchar(63) NOT NULL,
                route_revision varchar(128) NOT NULL,
                recovery_generation varchar(128) NOT NULL,
                status varchar(16) NOT NULL,
                attempt_generation integer NOT NULL,
                receipt_version integer NOT NULL,
                observed_effect varchar(32) NOT NULL,
                cancel_requested boolean NOT NULL DEFAULT false,
                export_id uuid UNIQUE,
                export_ref json,
                destination_ref varchar(128),
                retention_ref varchar(128),
                manifest json,
                backend_pid integer,
                backend_start varchar(128),
                database_oid varchar(32)
            );

            CREATE TABLE provisioning.tenant_pg_lifecycle_outbox (
                operation_id uuid PRIMARY KEY,
                resource_ref varchar(128) NOT NULL,
                incarnation varchar(128) NOT NULL,
                effect varchar(32) NOT NULL,
                receipt_version integer NOT NULL
            );
            SQL);

        $tables = <<<'SQL'
            provisioning.tenant_pg_clusters,
            provisioning.tenant_pg_templates,
            provisioning.tenant_pg_resources,
            provisioning.tenant_pg_operations,
            provisioning.tenant_pg_provision_attempts,
            provisioning.tenant_pg_control,
            provisioning.tenant_pg_lifecycle_operations,
            provisioning.tenant_pg_lifecycle_outbox
            SQL;
        $db->unprepared(<<<SQL
            REVOKE ALL ON TABLE {$tables} FROM PUBLIC;
            GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE {$tables} TO cp_runtime, cp_worker;
            REVOKE TRUNCATE ON TABLE {$tables} FROM cp_runtime, cp_worker;
            GRANT SELECT ON TABLE {$tables} TO flexcrm_archiver, flexcrm_replicator;
            RESET ROLE;
            SQL);
    }

    public function down(): void
    {
        MigrationDownGuard::assertAllowed($this->getConnection());

        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            SET LOCAL lock_timeout = '2s';
            SET LOCAL statement_timeout = '60s';
            SET LOCAL ROLE cp_owner;
            DROP TABLE IF EXISTS
                provisioning.tenant_pg_lifecycle_outbox,
                provisioning.tenant_pg_lifecycle_operations,
                provisioning.tenant_pg_control,
                provisioning.tenant_pg_provision_attempts,
                provisioning.tenant_pg_operations,
                provisioning.tenant_pg_resources,
                provisioning.tenant_pg_templates,
                provisioning.tenant_pg_clusters;
            RESET ROLE;
            SQL);
    }
};
