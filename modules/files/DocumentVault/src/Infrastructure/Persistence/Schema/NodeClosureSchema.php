<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Schema;

use Illuminate\Database\Connection;

final class NodeClosureSchema
{
    public static function create(Connection $db): void
    {
        $db->unprepared(<<<'SQL'
            LOCK TABLE files.v_nodes IN SHARE ROW EXCLUSIVE MODE;
            ALTER TABLE files.v_nodes ADD CONSTRAINT uq_v_nodes_tenant_drive_id UNIQUE (tenant_id, drive_id, id);
            CREATE TABLE files.v_node_ancestors (
                tenant_id uuid NOT NULL, drive_id uuid NOT NULL,
                ancestor_id uuid NOT NULL, descendant_id uuid NOT NULL,
                depth smallint NOT NULL, crosses_boundary boolean NOT NULL DEFAULT false,
                PRIMARY KEY (tenant_id, drive_id, ancestor_id, descendant_id),
                CHECK (depth >= 0 AND (depth = 0) = (ancestor_id = descendant_id)),
                CHECK (depth > 0 OR crosses_boundary = false),
                FOREIGN KEY (tenant_id, drive_id, ancestor_id)
                    REFERENCES files.v_nodes (tenant_id, drive_id, id) ON DELETE CASCADE,
                FOREIGN KEY (tenant_id, drive_id, descendant_id)
                    REFERENCES files.v_nodes (tenant_id, drive_id, id) ON DELETE CASCADE
            );
            CREATE INDEX idx_v_node_ancestors_open_anc ON files.v_node_ancestors
                (tenant_id, drive_id, ancestor_id, descendant_id) INCLUDE (depth) WHERE NOT crosses_boundary;
            CREATE INDEX idx_v_node_ancestors_open_desc ON files.v_node_ancestors
                (tenant_id, drive_id, descendant_id, ancestor_id) INCLUDE (depth) WHERE NOT crosses_boundary;
            CREATE INDEX idx_v_node_ancestors_desc_full ON files.v_node_ancestors
                (tenant_id, drive_id, descendant_id, ancestor_id) INCLUDE (depth, crosses_boundary);

            CREATE FUNCTION files.trg_guard_node_rehome() RETURNS trigger
            LANGUAGE plpgsql SET search_path = pg_catalog, files, pg_temp AS $$
            BEGIN
                IF OLD.drive_id IS DISTINCT FROM NEW.drive_id OR (
                    NEW.parent_id IS DISTINCT FROM OLD.parent_id AND EXISTS (
                        SELECT 1 FROM files.v_nodes p WHERE p.id = NEW.parent_id
                            AND p.tenant_id = OLD.tenant_id AND p.drive_id <> OLD.drive_id
                    )
                ) THEN
                    IF EXISTS (
                            SELECT 1 FROM files.doc_legal_holds h
                            WHERE (h.company_id, h.drive_id) = (OLD.tenant_id, OLD.drive_id)
                              AND h.released_at IS NULL AND (
                                  h.target_type = 'drive'
                                  OR EXISTS (
                                      SELECT 1 FROM files.v_node_ancestors a
                                      WHERE (a.tenant_id, a.drive_id) = (h.company_id, h.drive_id)
                                        AND h.target_type = 'node'
                                        AND (a.ancestor_id, a.descendant_id) IN
                                            ((OLD.id, h.target_id), (h.target_id, OLD.id))
                                  )
                                  OR EXISTS (
                                      SELECT 1 FROM files.v_file_revisions r
                                      JOIN files.v_files f ON (f.tenant_id, f.id) = (r.tenant_id, r.file_id)
                                      JOIN files.v_node_ancestors a ON (a.tenant_id, a.descendant_id) = (f.tenant_id, f.node_id)
                                      WHERE (a.tenant_id, a.drive_id, a.ancestor_id) = (h.company_id, h.drive_id, OLD.id)
                                        AND h.target_type = 'file_revision' AND r.id = h.target_id
                                  )
                              )
                    ) THEN
                        RAISE EXCEPTION 'Move would remove a node from a legal hold' USING ERRCODE = 'P0423';
                    END IF;
                    RAISE EXCEPTION 'A node cannot change drives' USING ERRCODE = '23514';
                END IF;
                IF (OLD.id, OLD.tenant_id) IS DISTINCT FROM (NEW.id, NEW.tenant_id) THEN
                    RAISE EXCEPTION 'A node identity is immutable' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END $$;
            REVOKE ALL ON FUNCTION files.trg_guard_node_rehome() FROM PUBLIC;
            CREATE TRIGGER trg_guard_node_rehome BEFORE UPDATE OF parent_id, tenant_id, drive_id, id ON files.v_nodes
                FOR EACH ROW EXECUTE FUNCTION files.trg_guard_node_rehome();

            CREATE FUNCTION files.trg_sync_node_closure() RETURNS trigger
            LANGUAGE plpgsql SET search_path = pg_catalog, files, pg_temp AS $$
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    IF (OLD.parent_id, OLD.inherit_grants) IS NOT DISTINCT FROM (NEW.parent_id, NEW.inherit_grants) THEN
                        RETURN NEW;
                    END IF;
                    IF EXISTS (
                        SELECT 1 FROM files.v_node_ancestors
                        WHERE tenant_id = NEW.tenant_id AND drive_id = NEW.drive_id
                          AND ancestor_id = NEW.id AND descendant_id = NEW.parent_id
                    ) THEN
                        RAISE EXCEPTION 'Node move would create a cycle' USING ERRCODE = '23514';
                    END IF;

                    IF NEW.parent_id IS DISTINCT FROM OLD.parent_id AND EXISTS (
                        SELECT 1 FROM files.doc_legal_holds h
                        JOIN files.v_node_ancestors a
                            ON (a.tenant_id, a.drive_id, a.ancestor_id) = (h.company_id, h.drive_id, h.target_id)
                        WHERE (h.company_id, h.drive_id, a.descendant_id) = (OLD.tenant_id, OLD.drive_id, OLD.id)
                          AND h.target_type = 'node' AND h.released_at IS NULL AND a.depth > 0
                          AND NOT EXISTS (
                              SELECT 1 FROM files.v_node_ancestors parent
                              WHERE (parent.tenant_id, parent.drive_id, parent.ancestor_id, parent.descendant_id)
                                  = (a.tenant_id, a.drive_id, a.ancestor_id, NEW.parent_id)
                          )
                    ) THEN
                        RAISE EXCEPTION 'Move would remove a node from a legal hold' USING ERRCODE = 'P0423';
                    END IF;

                    DELETE FROM files.v_node_ancestors edge
                    USING files.v_node_ancestors above, files.v_node_ancestors below
                    WHERE (edge.tenant_id, edge.drive_id) = (NEW.tenant_id, NEW.drive_id)
                      AND (above.tenant_id, above.drive_id) = (edge.tenant_id, edge.drive_id)
                      AND (below.tenant_id, below.drive_id) = (edge.tenant_id, edge.drive_id)
                      AND above.descendant_id = NEW.id AND above.depth > 0
                      AND below.ancestor_id = NEW.id
                      AND (edge.ancestor_id, edge.descendant_id) = (above.ancestor_id, below.descendant_id);
                ELSE
                    INSERT INTO files.v_node_ancestors (tenant_id, drive_id, ancestor_id, descendant_id, depth)
                    VALUES (NEW.tenant_id, NEW.drive_id, NEW.id, NEW.id, 0);
                END IF;

                IF NEW.parent_id IS NOT NULL THEN
                    IF NOT EXISTS (
                        SELECT 1 FROM files.v_node_ancestors
                        WHERE tenant_id = NEW.tenant_id AND drive_id = NEW.drive_id
                          AND ancestor_id = NEW.parent_id AND descendant_id = NEW.parent_id
                    ) THEN
                        RAISE EXCEPTION 'Parent closure is missing in this drive' USING ERRCODE = '23503';
                    END IF;

                    INSERT INTO files.v_node_ancestors
                        (tenant_id, drive_id, ancestor_id, descendant_id, depth, crosses_boundary)
                    SELECT NEW.tenant_id, NEW.drive_id, above.ancestor_id, below.descendant_id,
                           above.depth + 1 + below.depth,
                           above.crosses_boundary OR NOT NEW.inherit_grants OR below.crosses_boundary
                    FROM files.v_node_ancestors above
                    CROSS JOIN files.v_node_ancestors below
                    WHERE (above.tenant_id, above.drive_id, above.descendant_id) = (NEW.tenant_id, NEW.drive_id, NEW.parent_id)
                      AND (below.tenant_id, below.drive_id, below.ancestor_id) = (NEW.tenant_id, NEW.drive_id, NEW.id);
                END IF;
                RETURN NEW;
            END $$;
            REVOKE ALL ON FUNCTION files.trg_sync_node_closure() FROM PUBLIC;
            CREATE TRIGGER trg_sync_node_closure
                AFTER INSERT OR UPDATE OF parent_id, inherit_grants ON files.v_nodes
                FOR EACH ROW EXECUTE FUNCTION files.trg_sync_node_closure();
            SQL);
    }

    public static function backfill(Connection $db): void
    {
        // A one-time traversal from existing roots identifies corrupt or disconnected trees.
        $db->unprepared(<<<'SQL'
            WITH RECURSIVE tree AS (
                SELECT tenant_id, drive_id, id, ARRAY[id] AS ids, ARRAY[inherit_grants] AS inherits
                FROM files.v_nodes WHERE parent_id IS NULL
                UNION ALL
                SELECT n.tenant_id, n.drive_id, n.id, t.ids || n.id, t.inherits || n.inherit_grants
                FROM tree t JOIN files.v_nodes n
                ON (n.tenant_id, n.drive_id, n.parent_id) = (t.tenant_id, t.drive_id, t.id)
            )
            INSERT INTO files.v_node_ancestors
                (tenant_id, drive_id, ancestor_id, descendant_id, depth, crosses_boundary)
            SELECT t.tenant_id, t.drive_id, t.ids[pos], t.id, cardinality(t.ids) - pos,
                   false = ANY(t.inherits[(pos + 1):])
            FROM tree t CROSS JOIN LATERAL generate_subscripts(t.ids, 1) AS positions(pos);

            DO $$ BEGIN
                IF EXISTS (
                    SELECT 1 FROM files.v_nodes n WHERE NOT EXISTS (
                        SELECT 1 FROM files.v_node_ancestors c
                        WHERE (c.tenant_id, c.drive_id, c.ancestor_id, c.descendant_id)
                            = (n.tenant_id, n.drive_id, n.id, n.id)
                    )
                ) THEN
                    RAISE EXCEPTION 'Node closure backfill found a disconnected or cyclic tree' USING ERRCODE = '23514';
                END IF;
            END $$;
            SQL);
    }

    public static function drop(Connection $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP TRIGGER trg_guard_node_rehome ON files.v_nodes;
            DROP FUNCTION files.trg_guard_node_rehome();
            DROP TRIGGER trg_sync_node_closure ON files.v_nodes;
            DROP FUNCTION files.trg_sync_node_closure();
            DROP TABLE files.v_node_ancestors;
            ALTER TABLE files.v_nodes DROP CONSTRAINT uq_v_nodes_tenant_drive_id;
            SQL);
    }
}
