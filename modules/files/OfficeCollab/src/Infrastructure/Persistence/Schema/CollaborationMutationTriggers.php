<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\Persistence\Schema;

use Illuminate\Database\Connection;

final class CollaborationMutationTriggers
{
    public static function create(Connection $db): void
    {
        $db->unprepared(<<<'SQL'
            CREATE FUNCTION files.collab_bump_subtree(company uuid, root_node uuid, drive uuid, inheriting_only boolean DEFAULT false) RETURNS void
            LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $$
            DECLARE target uuid;
            BEGIN
                FOR target IN
                    SELECT edge.descendant_id FROM files.v_node_ancestors edge
                        JOIN files.v_nodes node ON (node.tenant_id, node.id) = (edge.tenant_id, edge.descendant_id)
                    WHERE edge.tenant_id = company AND edge.drive_id = drive AND edge.ancestor_id = root_node
                        AND node.kind = 'document'
                        AND (NOT inheriting_only OR NOT edge.crosses_boundary)
                    ORDER BY edge.descendant_id
                LOOP
                    PERFORM files.collab_bump_permission(company, 'node:' || target::text);
                END LOOP;
            END $$;

            CREATE FUNCTION files.collab_bump_grant_node(company uuid, node_id uuid, subtree boolean) RETURNS void
            LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $$
            DECLARE drive uuid;
                    room boolean;
            BEGIN
                SELECT n.drive_id, n.kind = 'document' INTO drive, room
                FROM files.v_nodes n WHERE n.tenant_id = company AND n.id = node_id;
                IF drive IS NOT NULL AND subtree THEN
                    PERFORM files.collab_bump_subtree(company, node_id, drive, true);
                ELSIF room THEN
                    PERFORM files.collab_bump_permission(company, 'node:' || node_id::text);
                END IF;
            END $$;

            CREATE FUNCTION files.collab_on_grant_change() RETURNS trigger
            LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $$
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    PERFORM files.collab_bump_grant_node(NEW.tenant_id, NEW.node_id, NEW.scope = 'subtree');
                ELSIF TG_OP = 'DELETE' THEN
                    PERFORM files.collab_bump_grant_node(OLD.tenant_id, OLD.node_id, OLD.scope = 'subtree');
                ELSIF (OLD.tenant_id, OLD.node_id) IS NOT DISTINCT FROM (NEW.tenant_id, NEW.node_id) THEN
                    PERFORM files.collab_bump_grant_node(NEW.tenant_id, NEW.node_id, 'subtree' IN (OLD.scope, NEW.scope));
                ELSE
                    PERFORM files.collab_bump_grant_node(OLD.tenant_id, OLD.node_id, OLD.scope = 'subtree');
                    PERFORM files.collab_bump_grant_node(NEW.tenant_id, NEW.node_id, NEW.scope = 'subtree');
                END IF;
                RETURN NULL;
            END $$;

            CREATE FUNCTION files.collab_on_node_change() RETURNS trigger
            LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $$
            BEGIN
                PERFORM files.collab_bump_subtree(NEW.tenant_id, NEW.id, NEW.drive_id);
                IF OLD.drive_id <> NEW.drive_id THEN
                    PERFORM files.collab_bump_permission(OLD.tenant_id, 'drive:' || OLD.drive_id::text);
                END IF;
                RETURN NULL;
            END $$;

            CREATE FUNCTION files.collab_on_hold_placed() RETURNS trigger
            LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $$
            DECLARE held_node uuid;
            BEGIN
                IF NEW.target_type = 'drive' THEN
                    PERFORM files.collab_bump_permission(NEW.company_id, 'drive:' || NEW.drive_id::text);
                ELSIF NEW.target_type = 'node' THEN
                    PERFORM files.collab_bump_subtree(NEW.company_id, NEW.target_id, NEW.drive_id);
                ELSE
                    SELECT f.node_id INTO STRICT held_node FROM files.v_file_revisions r
                    JOIN files.v_files f ON (f.tenant_id, f.id) = (r.tenant_id, r.file_id)
                    WHERE r.tenant_id = NEW.company_id AND r.id = NEW.target_id;
                    PERFORM files.collab_bump_subtree(NEW.company_id, held_node, NEW.drive_id);
                END IF;
                RETURN NULL;
            END $$;

            REVOKE ALL ON FUNCTION files.collab_bump_subtree(uuid, uuid, uuid, boolean), files.collab_bump_grant_node(uuid, uuid, boolean) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION files.collab_bump_subtree(uuid, uuid, uuid, boolean), files.collab_bump_grant_node(uuid, uuid, boolean) TO office_files_runtime, office_files_worker;
            REVOKE ALL ON FUNCTION files.collab_on_grant_change(), files.collab_on_node_change(), files.collab_on_hold_placed() FROM PUBLIC;

            CREATE TRIGGER zz_collab_grant_change AFTER INSERT OR UPDATE OR DELETE ON files.v_node_grants
                FOR EACH ROW EXECUTE FUNCTION files.collab_on_grant_change();
            CREATE TRIGGER zz_collab_node_change AFTER UPDATE OF parent_id, inherit_grants, drive_id, trashed_at ON files.v_nodes
                FOR EACH ROW WHEN ((OLD.parent_id, OLD.inherit_grants, OLD.drive_id, OLD.trashed_at)
                    IS DISTINCT FROM (NEW.parent_id, NEW.inherit_grants, NEW.drive_id, NEW.trashed_at))
                EXECUTE FUNCTION files.collab_on_node_change();
            CREATE TRIGGER zz_collab_hold_placed AFTER INSERT ON files.doc_legal_holds
                FOR EACH ROW EXECUTE FUNCTION files.collab_on_hold_placed();
            SQL);
    }

    public static function drop(Connection $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP TRIGGER zz_collab_hold_placed ON files.doc_legal_holds;
            DROP TRIGGER zz_collab_node_change ON files.v_nodes;
            DROP TRIGGER zz_collab_grant_change ON files.v_node_grants;
            DROP FUNCTION files.collab_on_hold_placed();
            DROP FUNCTION files.collab_on_node_change();
            DROP FUNCTION files.collab_on_grant_change();
            DROP FUNCTION files.collab_bump_grant_node(uuid, uuid, boolean);
            DROP FUNCTION files.collab_bump_subtree(uuid, uuid, uuid, boolean);
            SQL);
    }
}
