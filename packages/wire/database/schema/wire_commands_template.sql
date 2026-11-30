-- Render with WireCommandStore::schemaSql() using the cell's schema, table and tenant account GUC.
-- The runtime role needs SELECT and INSERT privileges and the UPDATE privilege required for row locks.
CREATE TABLE {{table}} (
    account_id uuid NOT NULL,
    incarnation varchar(128) COLLATE "C" NOT NULL,
    operation_name varchar(128) COLLATE "C" NOT NULL,
    idempotency_key varchar(128) COLLATE "C" NOT NULL,
    input_hash varchar(96) COLLATE "C" NOT NULL CHECK (input_hash ~ '^jcs-sha256-v1:[0-9a-f]{64}$'),
    subject_hash varchar(64) COLLATE "C" NOT NULL CHECK (subject_hash ~ '^[0-9a-f]{64}$'),
    response_status smallint NOT NULL CHECK (response_status IN (200, 202)),
    response_data json CHECK (pg_catalog.json_typeof(response_data) = 'object'),
    response_revision bigint CHECK (response_revision BETWEEN 0 AND 9007199254740991),
    created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    PRIMARY KEY (account_id, incarnation, operation_name, idempotency_key)
);

ALTER TABLE {{table}} ENABLE ROW LEVEL SECURITY;
ALTER TABLE {{table}} FORCE ROW LEVEL SECURITY;

CREATE POLICY wire_account_isolation ON {{table}}
    USING (account_id = (SELECT NULLIF(pg_catalog.current_setting('{{account_guc}}', true), '')::uuid))
    WITH CHECK (account_id = (SELECT NULLIF(pg_catalog.current_setting('{{account_guc}}', true), '')::uuid));
