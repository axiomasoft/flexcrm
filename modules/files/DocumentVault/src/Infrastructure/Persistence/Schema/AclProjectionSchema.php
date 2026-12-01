<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Schema;

use Illuminate\Database\Connection;

final class AclProjectionSchema
{
    public const array TABLES = [
        'ref_org_users', 'ref_acc_roles', 'ref_org_companies',
        'ref_org_departments', 'ref_org_members', 'crm_entity_acl_entries',
    ];

    public static function create(Connection $db): void
    {
        $db->unprepared(<<<'SQL'
            CREATE TABLE files.ref_org_users (
                company_id uuid NOT NULL, id uuid NOT NULL,
                is_active boolean NOT NULL DEFAULT true, synced_at timestamptz NOT NULL,
                PRIMARY KEY (company_id, id)
            );
            CREATE TABLE files.ref_acc_roles (
                company_id uuid NOT NULL, id uuid NOT NULL,
                slug text NOT NULL, synced_at timestamptz NOT NULL,
                PRIMARY KEY (company_id, id)
            );
            CREATE TABLE files.ref_org_companies (
                company_id uuid NOT NULL, id uuid NOT NULL, synced_at timestamptz NOT NULL,
                PRIMARY KEY (company_id, id), CHECK (company_id = id)
            );
            CREATE TABLE files.ref_org_departments (
                company_id uuid NOT NULL, id uuid NOT NULL, path ext.ltree NOT NULL,
                synced_at timestamptz NOT NULL, PRIMARY KEY (company_id, id)
            );
            CREATE INDEX idx_ref_org_departments_path ON files.ref_org_departments USING gist (path);
            CREATE TABLE files.ref_org_members (
                company_id uuid NOT NULL, user_id uuid NOT NULL, department_id uuid NOT NULL,
                member_role text NOT NULL CHECK (member_role IN ('member','head','deputy')),
                is_primary boolean NOT NULL DEFAULT false, is_active boolean NOT NULL DEFAULT true,
                synced_at timestamptz NOT NULL, PRIMARY KEY (company_id, user_id, department_id)
            );
            CREATE TABLE files.crm_entity_acl_entries (
                company_id uuid NOT NULL, drive_id uuid NOT NULL,
                entity_type text NOT NULL CHECK (entity_type IN ('crm_deal','cns_object')),
                entity_id uuid NOT NULL, acl_epoch bigint NOT NULL CHECK (acl_epoch > 0),
                subject_type text NOT NULL CHECK (subject_type IN ('org_user','acc_role','org_company','org_department')),
                subject_id uuid NOT NULL,
                vaulter_role text NOT NULL CHECK (vaulter_role IN ('previewer','reader','commenter','writer','organizer','owner')),
                updated_at timestamptz NOT NULL, PRIMARY KEY (company_id, drive_id, subject_type, subject_id)
            );
            CREATE INDEX idx_crm_entity_acl_entity ON files.crm_entity_acl_entries (company_id, entity_type, entity_id);

            ALTER TABLE files.v_drives ADD COLUMN acl_sync_epoch bigint NOT NULL DEFAULT 0 CHECK (acl_sync_epoch >= 0);
            CREATE FUNCTION files.trg_guard_entity_acl_epoch() RETURNS trigger
            LANGUAGE plpgsql SET search_path = pg_catalog, files, pg_temp AS $$
            BEGIN
                IF (TG_OP = 'INSERT' AND NEW.acl_sync_epoch <> 0) OR
                    (TG_OP = 'UPDATE' AND NEW.acl_sync_epoch IS DISTINCT FROM OLD.acl_sync_epoch
                        AND (current_user <> 'office_files_worker' OR NEW.acl_sync_epoch <= OLD.acl_sync_epoch)) THEN
                    RAISE EXCEPTION 'Entity ACL epochs advance only through the Files projection worker' USING ERRCODE = '42501';
                END IF;
                RETURN NEW;
            END $$;
            REVOKE ALL ON FUNCTION files.trg_guard_entity_acl_epoch() FROM PUBLIC;
            CREATE TRIGGER trg_guard_entity_acl_epoch BEFORE INSERT OR UPDATE OF acl_sync_epoch ON files.v_drives
                FOR EACH ROW EXECUTE FUNCTION files.trg_guard_entity_acl_epoch();
            SQL);
    }
}
