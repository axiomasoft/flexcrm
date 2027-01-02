<?php

declare(strict_types=1);

use Flex\Kernel\Database\MigrationDownGuard;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\MigrationSession;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'control_plane';

    public function up(): void
    {
        $db = DB::connection($this->getConnection());
        if ($db instanceof Connection) {
            MigrationSession::enter($db);
        }
        $this->upControlPlane($db);
        $db->unprepared('RESET ROLE');
    }

    public function upControlPlane(ConnectionInterface $db): void
    {
        // Preserve the existing account-scoped ENABLE + FORCE RLS and historical invoices.
        $db->unprepared(<<<'SQL'
            ALTER TABLE billing.billium_ar_invoices
                ADD COLUMN billium_binding_digest text CHECK (billium_binding_digest ~ '^sha256:[0-9a-f]{64}$'),
                ADD COLUMN billium_intent_ref text,
                ADD COLUMN billium_issue_receipt text,
                ADD COLUMN billium_payment_key text,
                ADD COLUMN billium_payment_digest text CHECK (billium_payment_digest ~ '^sha256:[0-9a-f]{64}$'),
                ADD COLUMN credits_granted_at timestamptz,
                ADD CONSTRAINT chk_billium_invoice_proof CHECK (
                    (billium_binding_digest IS NULL) = (billium_intent_ref IS NULL)
                    AND (billium_issue_receipt IS NULL OR billium_binding_digest IS NOT NULL)
                    AND (billium_payment_key IS NULL) = (billium_payment_digest IS NULL)
                    AND (billium_payment_key IS NULL OR billium_issue_receipt IS NOT NULL)
                    AND (credits_granted_at IS NULL OR billium_payment_digest IS NOT NULL)
                );
            CREATE UNIQUE INDEX uq_billium_invoice_payment ON billing.billium_ar_invoices
                (billium_payment_key) WHERE billium_payment_key IS NOT NULL;
            CREATE UNIQUE INDEX uq_billium_invoice_intent ON billing.billium_ar_invoices
                (seller_ref, environment, billium_intent_ref) WHERE billium_intent_ref IS NOT NULL;
            CREATE UNIQUE INDEX uq_billium_invoice_quote ON billing.billium_ar_invoices
                (account_id, quote_id) WHERE billium_binding_digest IS NOT NULL;
            SQL);
    }

    public function down(): void
    {
        MigrationDownGuard::assertAllowed('control_plane');
        $db = DB::connection($this->getConnection());
        if ($db instanceof Connection) {
            MigrationSession::enter($db);
        }
        $db->unprepared(<<<'SQL'
            ALTER TABLE billing.billium_ar_invoices
                DROP COLUMN credits_granted_at, DROP COLUMN billium_payment_digest,
                DROP COLUMN billium_payment_key, DROP COLUMN billium_issue_receipt,
                DROP COLUMN billium_intent_ref, DROP COLUMN billium_binding_digest;
            RESET ROLE;
            SQL);
    }
};
