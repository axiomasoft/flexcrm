<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Schema;

use Illuminate\Database\Connection;

final class SheetProjectionReadyTrigger
{
    public static function create(Connection $db): void
    {
        $db->unprepared(<<<'SQL'
            CREATE FUNCTION files.sheets_stage_projection_ready() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp
            AS $function$
            DECLARE
                build files.v_sheets_projection_builds%ROWTYPE;
                doc record;
                event_type constant text := 'vaulter.sheets.projection_ready';
                emitted timestamptz;
            BEGIN
                IF TG_OP = 'UPDATE' AND NEW.build_id = OLD.build_id THEN
                    RETURN NEW;
                END IF;
                SELECT * INTO STRICT build FROM files.v_sheets_projection_builds
                    WHERE id = NEW.build_id AND document_id = NEW.document_id AND tenant_id = NEW.tenant_id
                        AND state = 'ready';
                SELECT d.node_id, n.drive_id INTO STRICT doc
                    FROM files.v_documents d
                    JOIN files.v_nodes n ON n.id = d.node_id AND n.tenant_id = d.tenant_id
                    WHERE d.id = NEW.document_id AND d.tenant_id = NEW.tenant_id;
                IF EXISTS (
                    SELECT 1 FROM files.v_sheets_projection_cells
                    WHERE tenant_id = NEW.tenant_id AND build_id = NEW.build_id OFFSET 250000
                ) THEN
                    RAISE EXCEPTION 'Sheet projection has too many populated cells' USING ERRCODE = '23514';
                END IF;

                emitted := clock_timestamp();
                INSERT INTO files.v_outbox
                    (event_id, tenant_id, scope_kind, scope_id, aggregate_type, aggregate_id, sequence,
                     type, external, payload, created_at, staged_at)
                VALUES (
                    NEW.build_id::text, NEW.tenant_id, 'drive', doc.drive_id::text, 'node', doc.node_id::text,
                    NULL, event_type, true,
                    jsonb_build_object(
                        'id', NEW.build_id, 'type', event_type, 'version', 1, 'source', 'vaulter',
                        'time', to_char(emitted AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.MS"Z"'),
                        'tenant_id', NEW.tenant_id, 'drive_id', doc.drive_id,
                        'subject', jsonb_build_object('type', 'node', 'id', doc.node_id),
                        'sequence', NULL, 'actor', jsonb_build_object('type', 'system', 'id', NULL),
                        'correlation_id', NEW.build_id, 'changes', NULL,
                        'data', jsonb_build_object(
                            'document_id', NEW.document_id, 'build_id', NEW.build_id,
                            'generation', build.generation, 'position', build.source_position, 'sha256', build.source_sha256)
                    ), emitted, emitted
                ) ON CONFLICT (event_id) DO NOTHING;
                RETURN NEW;
            END
            $function$;
            REVOKE ALL ON FUNCTION files.sheets_stage_projection_ready() FROM PUBLIC;
            CREATE TRIGGER sheets_stage_projection_ready
                AFTER INSERT OR UPDATE OF build_id ON files.v_sheets_projection_heads
                FOR EACH ROW EXECUTE FUNCTION files.sheets_stage_projection_ready();
            SQL);
    }

    public static function drop(Connection $db): void
    {
        $db->statement('DROP TRIGGER sheets_stage_projection_ready ON files.v_sheets_projection_heads');
        $db->statement('DROP FUNCTION files.sheets_stage_projection_ready()');
    }
}
