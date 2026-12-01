<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Schema;

use Illuminate\Database\Connection;

final class LegalHoldSchema
{
    public static function create(Connection $db): void
    {
        $db->unprepared(<<<'SQL'
            CREATE TABLE files.doc_legal_holds (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL, drive_id uuid NOT NULL,
                target_type text NOT NULL CHECK (target_type IN ('drive','node','file_revision')),
                target_id uuid NOT NULL, CHECK (target_type <> 'drive' OR target_id = drive_id),
                basis_code text NOT NULL CHECK (basis_code IN ('fz402_art29','nk_art23','hr_archive','litigation','audit')),
                case_reference text,
                reporting_year smallint CHECK (reporting_year BETWEEN 1990 AND 2200),
                retention_years smallint CHECK (retention_years >= 5),
                hold_until timestamptz,
                placed_by_user_id uuid NOT NULL,
                placed_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                released_at timestamptz, released_by_user_id uuid, release_reason text,
                break_glass_approver_user_id uuid, break_glass_ticket text, break_glass_attestation_sha256 bytea,
                CHECK (basis_code NOT IN ('fz402_art29','nk_art23','hr_archive') OR
                    (reporting_year IS NOT NULL AND retention_years IS NOT NULL AND hold_until IS NOT NULL)),
                CHECK ((released_at IS NULL AND released_by_user_id IS NULL AND release_reason IS NULL) OR
                    (released_at IS NOT NULL AND released_by_user_id IS NOT NULL
                     AND release_reason IS NOT NULL AND length(btrim(release_reason)) >= 10)),
                CHECK ((break_glass_approver_user_id IS NULL AND break_glass_ticket IS NULL AND break_glass_attestation_sha256 IS NULL) OR
                    (released_at IS NOT NULL AND break_glass_approver_user_id IS NOT NULL
                     AND break_glass_approver_user_id <> released_by_user_id AND break_glass_ticket IS NOT NULL
                     AND char_length(btrim(break_glass_ticket)) >= 8 AND break_glass_attestation_sha256 IS NOT NULL
                     AND octet_length(break_glass_attestation_sha256) = 32))
            );
            CREATE INDEX idx_doc_legal_holds_active_target ON files.doc_legal_holds
                (company_id, target_type, target_id, id) WHERE released_at IS NULL;
            CREATE INDEX idx_doc_legal_holds_active_drive ON files.doc_legal_holds
                (company_id, drive_id, id) WHERE released_at IS NULL;

            CREATE FUNCTION files.trg_doc_legal_holds_enforce() RETURNS trigger
            LANGUAGE plpgsql SET search_path = pg_catalog, files, pg_temp AS $$
            DECLARE
                statutory boolean;
            BEGIN
                IF TG_OP IN ('DELETE', 'TRUNCATE') THEN
                    RAISE EXCEPTION 'Physical removal of legal holds is prohibited' USING ERRCODE = '42501';
                END IF;

                statutory := NEW.basis_code IN ('fz402_art29', 'nk_art23', 'hr_archive');
                IF TG_OP = 'INSERT' THEN
                    IF NEW.released_at IS NOT NULL OR NEW.released_by_user_id IS NOT NULL OR NEW.release_reason IS NOT NULL THEN
                        RAISE EXCEPTION 'A legal hold must be active at placement' USING ERRCODE = '42501';
                    END IF;
                    IF current_user IN ('office_files_runtime', 'office_files_worker')
                        AND NEW.placed_by_user_id IS DISTINCT FROM
                            NULLIF(current_setting('flexcrm.actor_id', true), '')::uuid THEN
                        RAISE EXCEPTION 'Legal hold placement requires the bound actor' USING ERRCODE = '42501';
                    END IF;
                    PERFORM files.lock_legal_hold_target(NEW.company_id, NEW.drive_id, NEW.target_type, NEW.target_id);
                    NEW.placed_at := clock_timestamp();
                ELSE
                    IF OLD.released_at IS NOT NULL OR current_user <> 'org_tree_reader' THEN
                        RAISE EXCEPTION 'Legal holds require a separate authorized operation' USING ERRCODE = '42501';
                    END IF;
                    IF (NEW.id, NEW.company_id, NEW.drive_id, NEW.target_type, NEW.target_id, NEW.basis_code,
                        NEW.reporting_year, NEW.case_reference, NEW.placed_by_user_id, NEW.placed_at)
                        IS DISTINCT FROM
                       (OLD.id, OLD.company_id, OLD.drive_id, OLD.target_type, OLD.target_id, OLD.basis_code,
                        OLD.reporting_year, OLD.case_reference, OLD.placed_by_user_id, OLD.placed_at) THEN
                        RAISE EXCEPTION 'Legal hold target, basis and provenance are immutable' USING ERRCODE = '42501';
                    END IF;
                    IF (OLD.retention_years IS NOT NULL AND (NEW.retention_years IS NULL OR NEW.retention_years < OLD.retention_years))
                    OR (OLD.hold_until IS NULL AND NEW.hold_until IS NOT NULL)
                    OR (OLD.hold_until IS NOT NULL AND (NEW.hold_until IS NULL OR NEW.hold_until < OLD.hold_until)) THEN
                        RAISE EXCEPTION 'Legal hold retention cannot be shortened' USING ERRCODE = '42501';
                    END IF;
                    IF statutory AND NEW.released_at IS NOT NULL AND OLD.hold_until > clock_timestamp()
                       AND (NOT pg_has_role(session_user, 'office_files_maintenance', 'MEMBER')
                            OR NEW.break_glass_approver_user_id IS NULL OR NEW.break_glass_ticket IS NULL
                            OR NEW.break_glass_attestation_sha256 IS NULL) THEN
                        RAISE EXCEPTION 'Early statutory release requires an authorized dual-control operation' USING ERRCODE = '42501';
                    END IF;
                END IF;

                IF statutory AND (NEW.reporting_year IS NULL OR NEW.retention_years IS NULL OR NEW.hold_until IS NULL
                    OR NEW.hold_until < make_timestamptz(NEW.reporting_year + greatest(5, NEW.retention_years) + 1, 1, 1, 0, 0, 0, 'UTC')) THEN
                    RAISE EXCEPTION 'Legal hold is below the statutory minimum' USING ERRCODE = '22023';
                END IF;
                RETURN NEW;
            END $$;
            SQL);
        self::createTargetLock($db);
        $db->unprepared(<<<'SQL'
            REVOKE ALL ON FUNCTION files.trg_doc_legal_holds_enforce() FROM PUBLIC;
            GRANT SELECT ON files.doc_legal_holds TO org_tree_reader;
            GRANT UPDATE (hold_until, retention_years, released_at, released_by_user_id, release_reason,
                break_glass_approver_user_id, break_glass_ticket, break_glass_attestation_sha256)
                ON files.doc_legal_holds TO org_tree_reader;
            CREATE TRIGGER trg_doc_legal_holds_guard BEFORE INSERT OR UPDATE OR DELETE ON files.doc_legal_holds
                FOR EACH ROW EXECUTE FUNCTION files.trg_doc_legal_holds_enforce();
            CREATE TRIGGER trg_doc_legal_holds_no_truncate BEFORE TRUNCATE ON files.doc_legal_holds
                FOR EACH STATEMENT EXECUTE FUNCTION files.trg_doc_legal_holds_enforce();
            SQL);
    }

    private static function createTargetLock(Connection $db): void
    {
        $db->unprepared(<<<'SQL'
            CREATE FUNCTION files.lock_legal_hold_target(cid uuid, did uuid, kind text, target uuid) RETURNS void
            LANGUAGE plpgsql SET search_path = pg_catalog, files, pg_temp AS $$
            DECLARE
                node_id uuid := target;
                target_file_id uuid;
            BEGIN
                -- Use the same drive aggregate lock as Vaulter's tree writers.
                PERFORM pg_advisory_xact_lock_shared(hashtextextended('vaulter:drives:' || did::text, 0));
                PERFORM id FROM files.v_drives WHERE tenant_id = cid AND id = did AND status <> 'deleting'
                    ORDER BY id FOR KEY SHARE;
                IF NOT FOUND THEN
                    RAISE EXCEPTION 'Legal hold target drive is unavailable' USING ERRCODE = '23503';
                END IF;
                IF kind = 'drive' THEN RETURN; END IF;
                IF kind = 'file_revision' THEN
                    SELECT f.node_id, f.id INTO node_id, target_file_id
                    FROM files.v_file_revisions r
                    JOIN files.v_files f ON f.id = r.file_id AND f.tenant_id = r.tenant_id
                    WHERE r.tenant_id = cid AND r.id = target;
                END IF;
                PERFORM id FROM files.v_nodes n WHERE n.tenant_id = cid AND n.drive_id = did AND n.id = node_id
                    ORDER BY id FOR KEY SHARE OF n;
                IF NOT FOUND THEN
                    RAISE EXCEPTION 'Legal hold target node is unavailable' USING ERRCODE = '23503';
                END IF;
                IF kind = 'file_revision' THEN
                    PERFORM id FROM files.v_files f WHERE f.tenant_id = cid AND f.id = target_file_id AND f.node_id = node_id
                        ORDER BY id FOR KEY SHARE OF f;
                    IF NOT FOUND THEN
                        RAISE EXCEPTION 'Legal hold target file is unavailable' USING ERRCODE = '23503';
                    END IF;
                    PERFORM id FROM files.v_file_revisions r WHERE r.tenant_id = cid AND r.id = target AND r.file_id = target_file_id
                        ORDER BY id FOR KEY SHARE OF r;
                    IF NOT FOUND THEN
                        RAISE EXCEPTION 'Legal hold target revision is unavailable' USING ERRCODE = '23503';
                    END IF;
                END IF;
            END $$;
            REVOKE ALL ON FUNCTION files.lock_legal_hold_target(uuid,uuid,text,uuid) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION files.lock_legal_hold_target(uuid,uuid,text,uuid)
                TO office_files_runtime, office_files_worker, office_files_maintenance, office_files_migrator;
            SQL);
    }

    public static function drop(Connection $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP TABLE files.doc_legal_holds;
            DROP FUNCTION files.trg_doc_legal_holds_enforce();
            DROP FUNCTION files.lock_legal_hold_target(uuid,uuid,text,uuid);
            SQL);
    }
}
