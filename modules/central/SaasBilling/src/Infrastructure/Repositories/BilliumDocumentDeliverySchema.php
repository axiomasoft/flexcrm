<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Infrastructure\Repositories;

use Illuminate\Database\Connection;

/** The PR-2 DDL delta for the P0.7a package pin. */
final class BilliumDocumentDeliverySchema
{
    public static function install(Connection $db): void
    {
        foreach (['billium_document_finalization', 'billium_document_series', 'billium_document_legal'] as $table) {
            $db->statement("ALTER TABLE billing.{$table} DROP CONSTRAINT {$table}_document_type_check,
                ADD CONSTRAINT {$table}_document_type_check
                CHECK (document_type IN ('invoice', 'credit_note', 'correction', 'act', 'upd'))");
        }
        $db->unprepared(<<<'SQL'
            ALTER TABLE billing.billium_document_legal
                ADD linked_invoice_ref text,
                ADD linked_invoice_document_id bigint REFERENCES billing.billium_document_legal(id) ON DELETE RESTRICT,
                ADD UNIQUE (id, seller_ref, environment),
                ADD CHECK ((document_type IN ('act','upd')) = (linked_invoice_document_id IS NOT NULL)),
                ADD CHECK ((linked_invoice_document_id IS NULL) = (linked_invoice_ref IS NULL));

            CREATE FUNCTION billing.billium_closing_invoice_guard() RETURNS trigger
            LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $$
            DECLARE parent_id bigint;
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    IF (NEW.linked_invoice_ref, NEW.linked_invoice_document_id) IS DISTINCT FROM
                       (OLD.linked_invoice_ref, OLD.linked_invoice_document_id) THEN
                        RAISE EXCEPTION 'closing invoice link is immutable' USING ERRCODE = '23514';
                    END IF;
                ELSIF NEW.document_type IN ('act', 'upd') THEN
                    SELECT id INTO parent_id FROM billing.billium_document_legal
                    WHERE seller_ref = NEW.seller_ref AND environment = NEW.environment
                      AND legal_document_ref = NEW.linked_invoice_ref AND document_type = 'invoice' AND status = 'issued'
                    FOR SHARE;
                    IF parent_id IS NULL OR (NEW.linked_invoice_document_id IS NOT NULL
                        AND NEW.linked_invoice_document_id <> parent_id) THEN
                        RAISE EXCEPTION 'closing document requires an issued invoice in scope' USING ERRCODE = '23503';
                    END IF;
                    NEW.linked_invoice_document_id := parent_id;
                END IF;
                RETURN NEW;
            END $$;
            REVOKE ALL ON FUNCTION billing.billium_closing_invoice_guard() FROM PUBLIC;
            CREATE TRIGGER billium_closing_invoice_link BEFORE INSERT OR UPDATE OF linked_invoice_ref, linked_invoice_document_id
                ON billing.billium_document_legal FOR EACH ROW EXECUTE FUNCTION billing.billium_closing_invoice_guard();

            CREATE TABLE billing.billium_document_delivery (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                legal_document_id bigint NOT NULL,
                seller_ref text NOT NULL,
                environment text NOT NULL CHECK (environment IN ('test', 'live')),
                attempt_key text NOT NULL,
                channel text NOT NULL,
                status text NOT NULL CHECK (status IN ('queued', 'sent', 'delivered', 'signed', 'rejected', 'failed')),
                external_envelope_id text,
                signed_at timestamptz,
                rejection_reason text,
                version integer NOT NULL DEFAULT 1 CHECK (version >= 1),
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                UNIQUE (seller_ref, environment, legal_document_id, attempt_key),
                FOREIGN KEY (legal_document_id, seller_ref, environment)
                    REFERENCES billing.billium_document_legal(id, seller_ref, environment) ON DELETE RESTRICT,
                CHECK ((status = 'signed') = (signed_at IS NOT NULL))
            );
            GRANT SELECT, INSERT, UPDATE (status, external_envelope_id, signed_at, rejection_reason, version, updated_at)
                ON billing.billium_document_delivery TO cp_runtime;
            SQL);
    }
}
