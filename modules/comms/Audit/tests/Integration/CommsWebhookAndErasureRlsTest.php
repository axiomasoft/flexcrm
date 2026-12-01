<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Tests\Integration;

use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Testing\ServiceComponentTestCase;
use FlexCrm\Modules\Audit\Tests\Support\AuditFixture;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\Group;
use Ramsey\Uuid\Uuid;

#[Group('postgres')]
final class CommsWebhookAndErasureRlsTest extends ServiceComponentTestCase
{
    public function testRuntimeRoleCannotReadForeignWebhookRowsOrModifyErasureReceipts(): void
    {
        $db = $this->runtimeConnection();
        self::assertSame('comms_social_runtime', $db->scalar('SELECT current_user', [], false));
        $row = $db->selectOne('SELECT protocol, owner_id, resource_ref, incarnation, recovery_generation FROM public.tenant_binding WHERE singleton');
        self::assertNotNull($row);
        $binding = new TenantBindingExpectation($row->resource_ref, $row->incarnation, $row->recovery_generation, $row->protocol, $row->owner_id);
        $original = AuditFixture::scope($binding);
        $foreign = AuditFixture::scope($binding, AuditFixture::FOREIGN_COMPANY);
        $id = Uuid::uuid7()->toString();
        $digest = hash('sha256', '{}');
        TenantSqlTransaction::run($db, $foreign, function () use ($db, $foreign, $id, $digest): void {
            $db->insert(
                "INSERT INTO comms.webhook_subscriptions (id, account_id, company_id, target_url, event_types,
                    signing_secret_encrypted, create_key) VALUES (?, ?, ?, 'https://example.org/hook',
                    ARRAY['comms.message.posted'], decode('00', 'hex'), ?)",
                [$id, $foreign->accountId, $foreign->scopeId, $id],
            );
            $db->insert(
                "INSERT INTO comms.webhook_deliveries (id, account_id, company_id, subscription_id, outbox_event_id,
                    event_type, traceparent, raw_body, payload_jcs_sha256, destination_url, status)
                 VALUES (?, ?, ?, ?, ?, 'comms.message.posted', '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
                    '{}', ?, 'https://example.org/hook', 'dead_lettered')",
                [$id, $foreign->accountId, $foreign->scopeId, $id, $id, $digest],
            );
            $db->insert(
                'INSERT INTO comms.webhook_dlq (id, account_id, company_id, delivery_id, delivery_revision, subscription_id,
                    outbox_event_id, payload_jcs_sha256, attempt_count, dead_lettered_at)
                 VALUES (?, ?, ?, ?, 1, ?, ?, ?, 10, statement_timestamp())',
                [$id, $foreign->accountId, $foreign->scopeId, $id, $id, $id, $digest],
            );
            $db->insert(
                "INSERT INTO comms.msg_erasure_jobs (id, account_id, company_id, idempotency_key, subject_id, subject_type,
                    erasure_mode, status, phase)
                 VALUES (?, ?, ?, ?, ?, 'user', 'anonymize_business_context', 'completed', 6)",
                [$id, $foreign->accountId, $foreign->scopeId, $id, AuditFixture::ACTOR],
            );
            $db->insert(
                "INSERT INTO comms.msg_erasure_receipts (id, account_id, company_id, erasure_job_id, subject_hash,
                    outcome, canonical_payload_jcs, signature) VALUES (?, ?, ?, ?, ?, 'completed', '{}', decode(repeat('00', 64), 'hex'))",
                [$id, $foreign->accountId, $foreign->scopeId, $id, $digest],
            );
        });
        foreach (['webhook_subscriptions', 'webhook_deliveries', 'webhook_dlq', 'msg_erasure_jobs', 'msg_erasure_receipts'] as $table) {
            $count = fn (): int => $db->table('comms.'.$table)->where('id', $id)->count();
            self::assertSame(1, TenantSqlTransaction::readOnly($db, $foreign, $count), $table);
            self::assertSame(0, TenantSqlTransaction::readOnly($db, $original, $count), $table);
            self::assertSame(0, $count(), $table);
        }
        foreach ([
            "UPDATE comms.msg_erasure_receipts SET outcome = 'completed_with_legal_holds' WHERE id = ?",
            'DELETE FROM comms.msg_erasure_receipts WHERE id = ?',
        ] as $sql) {
            try {
                TenantSqlTransaction::run($db, $foreign, fn () => $db->affectingStatement($sql, [$id]));
                self::fail('Runtime role mutated an append-only erasure receipt.');
            } catch (QueryException $error) {
                self::assertSame('42501', $error->errorInfo[0]);
            }
        }
    }
}
