<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\MigrationDownGuard;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\MigrationSession;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

require_once dirname(__DIR__, 4).'/modules/central/Entitlements/src/Infrastructure/Database/MigrationSession.php';

return new class extends Migration
{
    protected $connection = 'control_plane';

    public function up(): void
    {
        $db = DB::connection($this->getConnection());
        MigrationSession::enter($db);
        $db->unprepared(<<<'SQL'
            -- Keep the preflight and backfill on the same set of bindings, including old writers.
            LOCK TABLE entitlements.trf_pool_bindings, entitlements.trf_pool_binding_pools,
                entitlements.trf_binding_windows, entitlements.trf_reservation_parts IN ACCESS EXCLUSIVE MODE;
            DO $preflight$
            BEGIN
                IF EXISTS (
                    SELECT FROM entitlements.trf_pool_binding_pools
                    GROUP BY space_id, binding_id
                    HAVING count(*) <> count(DISTINCT priority) OR count(*) <> count(DISTINCT pool_id)
                ) OR EXISTS (
                    SELECT FROM entitlements.trf_pool_binding_pools p
                    LEFT JOIN entitlements.trf_pool_bindings b ON (b.space_id, b.id) = (p.space_id, p.binding_id)
                    WHERE b.id IS NULL OR b.meter_id <> p.meter_id OR p.priority NOT BETWEEN 0 AND 2147483646
                       OR (p.priority = 0) <> (p.pool_id = b.pool_id)
                ) THEN
                    RAISE EXCEPTION 'Conflicting legacy funding chain' USING ERRCODE = '23514';
                END IF;
            END
            $preflight$;

            ALTER TABLE entitlements.trf_pool_binding_pools
                ADD COLUMN rank integer,
                ADD COLUMN role varchar(24),
                ADD COLUMN sublimit_key text,
                ADD COLUMN created_at timestamptz NOT NULL DEFAULT now();

            UPDATE entitlements.trf_pool_binding_pools p
            SET rank = p.priority + 1,
                role = CASE WHEN p.priority = 0 THEN 'primary_included' ELSE 'secondary_topup' END,
                sublimit_key = CASE WHEN p.priority = 0 THEN b.sublimit_key END
            FROM entitlements.trf_pool_bindings b
            WHERE (b.space_id, b.id) = (p.space_id, p.binding_id);

            INSERT INTO entitlements.trf_pool_binding_pools (space_id, binding_id, priority, rank, role, pool_id, meter_id, sublimit_key)
                SELECT b.space_id, b.id, 0, 1, 'primary_included', b.pool_id, b.meter_id, b.sublimit_key
                FROM entitlements.trf_pool_bindings b
                WHERE NOT EXISTS (
                    SELECT FROM entitlements.trf_pool_binding_pools p
                    WHERE (p.space_id, p.binding_id, p.priority) = (b.space_id, b.id, 0)
                );

            ALTER TABLE entitlements.trf_pool_binding_pools
                ALTER COLUMN rank SET NOT NULL,
                ALTER COLUMN role SET NOT NULL,
                ADD UNIQUE (space_id, binding_id, rank),
                ADD CHECK (rank >= 1 AND priority = rank - 1 AND (
                    (rank = 1 AND role = 'primary_included')
                    OR (rank > 1 AND role = 'secondary_topup' AND sublimit_key IS NULL)
                ));
            CREATE UNIQUE INDEX trf_pool_binding_pools_single_primary_idx
                ON entitlements.trf_pool_binding_pools (space_id, binding_id) WHERE role = 'primary_included';

            ALTER TABLE entitlements.trf_pool_bindings
                ADD COLUMN scope_mode varchar(24) NOT NULL DEFAULT 'exact_leaf' CHECK (scope_mode = 'exact_leaf');
            ALTER TABLE entitlements.trf_binding_windows ADD COLUMN ancestor boolean NOT NULL DEFAULT false CHECK (NOT ancestor);
            ALTER TABLE entitlements.trf_reservation_parts
                ADD COLUMN rank integer,
                ADD COLUMN role varchar(24),
                ADD COLUMN grant_expires_at timestamptz,
                ADD COLUMN grant_version text,
                ADD COLUMN ancestor_binding_window_ids jsonb NOT NULL DEFAULT '[]'
                    CHECK (ancestor_binding_window_ids = '[]'::jsonb),
                ADD CHECK (CASE
                    WHEN role IS NULL THEN rank IS NULL
                    WHEN role = 'primary_included' THEN rank IS NOT DISTINCT FROM 1 AND pool_id IS NOT NULL
                    WHEN role = 'overage_consent' THEN rank IS NULL AND consent_window_id IS NOT NULL
                    ELSE false
                END);

            CREATE FUNCTION entitlements.trf_normalize_funding_link() RETURNS trigger
            LANGUAGE plpgsql SET search_path = pg_catalog, entitlements, pg_temp AS $link$
            DECLARE
                binding entitlements.trf_pool_bindings%ROWTYPE;
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    IF NEW IS DISTINCT FROM OLD THEN
                        RAISE EXCEPTION 'Funding links are immutable' USING ERRCODE = '23514';
                    END IF;
                    RETURN NEW;
                END IF;

                SELECT * INTO binding FROM entitlements.trf_pool_bindings
                    WHERE space_id = NEW.space_id AND id = NEW.binding_id FOR UPDATE;
                IF NOT FOUND THEN
                    RAISE EXCEPTION 'Unknown funding binding' USING ERRCODE = '23503';
                END IF;

                -- Historical secondary links survive the upgrade. Neither writer may create new ones.
                IF (NEW.rank IS NULL AND NEW.priority IS NULL)
                   OR NEW.rank <> 1 OR NEW.priority <> 0 OR NEW.role <> 'primary_included' THEN
                    RAISE EXCEPTION 'Only the primary funding rank is writable' USING ERRCODE = '23514';
                END IF;
                IF NEW.rank IS NULL THEN
                    NEW.rank := NEW.priority + 1;
                    NEW.sublimit_key := coalesce(NEW.sublimit_key, binding.sublimit_key);
                END IF;
                NEW.priority := coalesce(NEW.priority, NEW.rank - 1);
                NEW.role := coalesce(NEW.role, 'primary_included');
                NEW.meter_id := coalesce(NEW.meter_id, binding.meter_id);
                IF (NEW.pool_id, NEW.meter_id, NEW.sublimit_key)
                    IS DISTINCT FROM (binding.pool_id, binding.meter_id, binding.sublimit_key) THEN
                    RAISE EXCEPTION 'Primary funding link disagrees with binding' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END
            $link$;

            CREATE TRIGGER trf_normalize_funding_link_tg BEFORE INSERT OR UPDATE ON entitlements.trf_pool_binding_pools
                FOR EACH ROW EXECUTE FUNCTION entitlements.trf_normalize_funding_link();
            CREATE TRIGGER trf_funding_links_no_truncate BEFORE TRUNCATE ON entitlements.trf_pool_binding_pools
                FOR EACH STATEMENT EXECUTE FUNCTION entitlements.trf_usage_append_only();

            CREATE FUNCTION entitlements.trf_check_funding_primary() RETURNS trigger
            LANGUAGE plpgsql SET search_path = pg_catalog, entitlements, pg_temp AS $primary$
            DECLARE
                s uuid;
                b uuid;
                removed_primary boolean := false;
                binding entitlements.trf_pool_bindings%ROWTYPE;
            BEGIN
                IF TG_TABLE_NAME = 'trf_pool_bindings' THEN
                    -- A repeatable-read writer can miss a newly committed link even after locking.
                    -- Both clients change the primary by issuing a new binding revision.
                    IF TG_OP = 'UPDATE' AND (OLD.space_id, OLD.id, OLD.pool_id, OLD.meter_id, OLD.sublimit_key)
                        IS DISTINCT FROM (NEW.space_id, NEW.id, NEW.pool_id, NEW.meter_id, NEW.sublimit_key) THEN
                        RAISE EXCEPTION 'Funding identity requires a new binding' USING ERRCODE = '23514';
                    END IF;
                    s := NEW.space_id;
                    b := NEW.id;
                ELSIF TG_OP = 'DELETE' THEN
                    s := OLD.space_id;
                    b := OLD.binding_id;
                    removed_primary := OLD.rank = 1;
                ELSE
                    s := NEW.space_id;
                    b := NEW.binding_id;
                END IF;

                SELECT * INTO binding FROM entitlements.trf_pool_bindings WHERE space_id = s AND id = b FOR UPDATE;
                IF NOT FOUND THEN
                    RETURN NULL; -- Parent deletion cascades to its chain.
                END IF;

                -- A legacy insert has no chain. rankedPools reads its primary from the binding.
                IF ((removed_primary AND upper_inf(binding.known)) OR EXISTS (
                    SELECT FROM entitlements.trf_pool_binding_pools WHERE space_id = s AND binding_id = b
                )) AND NOT EXISTS (
                    SELECT FROM entitlements.trf_pool_binding_pools
                    WHERE space_id = s AND binding_id = b AND rank = 1
                      AND (pool_id, meter_id, sublimit_key)
                        IS NOT DISTINCT FROM (binding.pool_id, binding.meter_id, binding.sublimit_key)
                ) THEN
                    RAISE EXCEPTION 'Funding chain requires a matching primary' USING ERRCODE = '23514';
                END IF;
                RETURN NULL;
            END
            $primary$;

            CREATE CONSTRAINT TRIGGER trf_pool_binding_require_primary_tg
                AFTER INSERT OR UPDATE ON entitlements.trf_pool_bindings DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW EXECUTE FUNCTION entitlements.trf_check_funding_primary();
            CREATE CONSTRAINT TRIGGER trf_pool_binding_pools_require_primary_tg
                AFTER INSERT OR UPDATE OR DELETE ON entitlements.trf_pool_binding_pools DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW EXECUTE FUNCTION entitlements.trf_check_funding_primary();

            REVOKE EXECUTE ON FUNCTION entitlements.trf_normalize_funding_link(), entitlements.trf_check_funding_primary() FROM PUBLIC;
            RESET ROLE;
            SQL);
    }

    public function down(): void
    {
        MigrationDownGuard::assertAllowed($this->getConnection());
        throw new LogicException('Roll back the application with the expanded funding schema in place.');
    }
};
