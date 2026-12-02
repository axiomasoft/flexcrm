<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Tests\Integration;

use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Ports\TariffGatePort;
use FlexChassis\Kernel\Scope\{ScopeContext, ScopeMode, TenantBindingExpectation};
use FlexChassis\Outbox\Consumer\FencedConsumer;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexChassis\Runtime\{ConnectionHygiene, FileSecrets, QueueContextBoundary, QueueRegistry};
use FlexChassis\Testing\{LaravelDestructiveGuard, ServiceComponentTestCase};
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Signing\{WireContext, WireHeaderConfig};
use FlexChassis\Wire\Testing\{ContractDouble, DoubleServer};
use FlexChassis\Wire\Tests\Support\WireFixture;
use FlexChassis\Wire\{WireOperation, WireProtocol, WireResult};
use FlexCrm\Modules\Audit\Application\Erasure\ErasureRequest;
use FlexCrm\Modules\Audit\Application\Webhooks\Actions\DeliverOutboundWebhookJob;
use FlexCrm\Modules\Audit\Application\Webhooks\Ports\WebhookSecretCipher;
use FlexCrm\Modules\Audit\Application\Webhooks\Services\WebhookSignature;
use FlexCrm\Modules\Audit\Infrastructure\Erasure\Repositories\PgErasureJobs;
use FlexCrm\Modules\Audit\Infrastructure\Webhooks\{OutboundWebhookOutboxConsumer, OutboundWebhookProjection, WireProxymaWebhookDelivery};
use FlexCrm\Modules\Audit\Infrastructure\Webhooks\Repositories\{PgWebhookDeliveryStore, PgWebhookFanoutStore};
use FlexCrm\Modules\Audit\Tests\Support\AuditFixture;
use FlexCrm\Modules\Feed\Infrastructure\Erasure\LocalFeedSubjectErasure;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\Group;
use Ramsey\Uuid\Uuid;

require_once dirname(__DIR__, 5).'/packages/wire/tests/Support/WireFixture.php';
require_once __DIR__.'/../Support/AuditFixture.php';

#[Group('postgres')]
final class AuditWebhookAndErasureRlsTest extends ServiceComponentTestCase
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
                "INSERT INTO audit.sys_erasure_receipts (id, account_id, company_id, erasure_job_id, subject_hash,
                    outcome, canonical_payload_jcs, signature) VALUES (?, ?, ?, ?, ?, 'completed', '{}', decode(repeat('00', 64), 'hex'))",
                [$id, $foreign->accountId, $foreign->scopeId, $id, $digest],
            );
        });
        foreach (['comms.webhook_subscriptions', 'comms.webhook_deliveries', 'comms.webhook_dlq', 'comms.msg_erasure_jobs', 'audit.sys_erasure_receipts'] as $table) {
            $count = fn (): int => $db->table($table)->where('id', $id)->count();
            self::assertSame(1, TenantSqlTransaction::readOnly($db, $foreign, $count), $table);
            self::assertSame(0, TenantSqlTransaction::readOnly($db, $original, $count), $table);
            self::assertSame(0, $count(), $table);
        }
        foreach ([
            "UPDATE audit.sys_erasure_receipts SET outcome = 'completed_with_legal_holds' WHERE id = ?",
            'DELETE FROM audit.sys_erasure_receipts WHERE id = ?',
        ] as $sql) {
            try {
                TenantSqlTransaction::run($db, $foreign, fn () => $db->affectingStatement($sql, [$id]));
                self::fail('Runtime role mutated an append-only erasure receipt.');
            } catch (QueryException $error) {
                self::assertSame('42501', $error->errorInfo[0]);
            }
        }
    }

    public function testPublishedOutboxEventRunsTheQueueAndSendsSignedMetadata(): void
    {
        $scope = $this->scope();
        $worker = $this->workerDatabase();
        $db = $worker->connection('pgsql');
        $system = $this->systemScope($scope);
        $secret = str_repeat('w', 32);
        $subscription = Uuid::uuid7()->toString();
        $eventId = Uuid::uuid7()->toString();
        $writer = new OutboxWriter(rejectFloats: true);
        $runtime = $this->runtimeConnection();
        TenantSqlTransaction::run($runtime, $scope, function () use ($runtime, $scope, $secret, $subscription, $eventId, $writer): void {
            $runtime->insert(<<<'SQL'
                INSERT INTO comms.webhook_subscriptions (id, account_id, company_id, target_url, event_types,
                    signing_secret_encrypted, create_key, operator_id)
                VALUES (?, ?, ?, 'https://example.org/hook', ARRAY['comms.entity_discussion.created'],
                    decode(?, 'hex'), ?, ?)
                SQL, [$subscription, $scope->accountId, $scope->scopeId, bin2hex($secret), $subscription, $scope->actorId]);
            $event = $writer->buildEnvelope($eventId, 'comms.entity_discussion.created', 'messenger', 'intra_account',
                $scope->accountId, $scope->scopeId, 'company', $scope->scopeId, 'human', $scope->actorId, $scope->activeRoleId,
                'test:'.$eventId, 1, 1, WireFixture::TRACE, ['internal_note' => 'private']);
            self::assertSame($eventId, $writer->write($runtime, $event, [OutboundWebhookOutboxConsumer::CONSUMER])->eventId);
        });

        $fixture = new WireFixture();
        $feedHeaders = new WireHeaderConfig('FlexCrm', 'feed', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central', signatureSuffix: 'Context-Sig');
        $aiProtocol = new WireProtocol(
            new WireHeaderConfig('FlexCrm', 'ai', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central', signatureSuffix: 'Context-Sig'),
            $fixture,
            static fn (): int => WireFixture::NOW,
        );
        $feedProtocol = new WireProtocol($feedHeaders, $fixture, static fn (): int => WireFixture::NOW);
        $identity = WireContext::fromClaims(
            array_replace(WireFixture::claims(), [
                'issuer_cell' => 'feed',
                'audience_cell' => 'ai',
                'account_id' => $scope->accountId,
                'company_id' => $scope->scopeId,
            ]),
            $feedHeaders,
        );
        $operation = new WireOperation(WireProxymaWebhookDelivery::OPERATION, 'POST', WireProxymaWebhookDelivery::PATH);
        $observed = false;
        $double = new ContractDouble(new DoubleServer($aiProtocol, $operation,
            static function (WireCall $call) use ($db, $secret, $eventId, &$observed): WireResult {
                self::assertSame(0, $db->transactionLevel());
                $headers = (array) $call->payload()->headers;
                $body = base64_decode($call->payload()->body_base64, true);
                self::assertIsString($body);
                self::assertSame($eventId, json_decode($body, true, flags: JSON_THROW_ON_ERROR)['event_id']);
                self::assertStringNotContainsString('internal_note', $body);
                self::assertTrue(WebhookSignature::verify(time(), $headers['X-FlexCrm-Webhook-Timestamp'],
                    $headers['X-FlexCrm-Delivery-Id'], $body, $headers['X-FlexCrm-Signature'], $secret));
                $observed = true;

                return WireResult::applied((object) ['http_status' => 204]);
            },
        ));
        $gate = $this->createStub(TariffGatePort::class);
        $gate->method('hasFeature')->willReturn(true);
        $cipher = $this->createStub(WebhookSecretCipher::class);
        $cipher->method('decrypt')->willReturn($secret);
        $deliveries = new PgWebhookDeliveryStore($db, $writer);
        $job = new DeliverOutboundWebhookJob($deliveries,
            new WireProxymaWebhookDelivery(new WireClient($feedProtocol, $double, $worker->getConnections(...)), $identity),
            $cipher, $gate);

        $dir = sys_get_temp_dir().'/p66-webhook-'.bin2hex(random_bytes(6));
        self::assertTrue(mkdir($dir, 0700));
        $keyPath = $dir.'/queue-hmac.json';
        file_put_contents($keyPath, json_encode(['active' => 'test', 'keys' => ['test' => base64_encode(random_bytes(32))]], JSON_THROW_ON_ERROR));
        try {
            $this->app->make('config')->set('queue.default', 'sync');
            $hygiene = new ConnectionHygiene($worker);
            $queue = new QueueRegistry(new FileSecrets($dir), $hygiene);
            $queue->register(OutboundWebhookOutboxConsumer::JOB, static function (array $input) use ($job, $system): string {
                $job->handle($system, $input['delivery_id']);

                return $input['delivery_id'];
            });
            $this->app->instance(QueueContextBoundary::class, new QueueContextBoundary($queue, $hygiene));
            $consumer = new OutboundWebhookOutboxConsumer(new PgWebhookFanoutStore($db, new OutboundWebhookProjection(), $gate),
                $queue, $hygiene, static fn (): ScopeContext => $system);
            $result = (new FencedConsumer())->consumeBatch($db, $consumer, 'qualification-'.$eventId);
            self::assertGreaterThanOrEqual(1, $result->ackedCount);
            self::assertTrue($observed);
            self::assertSame('succeeded', TenantSqlTransaction::readOnly($db, $system, fn () => $db
                ->table('comms.webhook_deliveries')->where('outbox_event_id', $eventId)->value('status')));
        } finally {
            unlink($keyPath);
            rmdir($dir);
        }
    }

    public function testLocalFeedErasureRemovesSubjectTargetsWithinTransaction(): void
    {
        $scope = $this->scope();
        $db = $this->runtimeConnection();
        $postId = Uuid::uuid7()->toString();
        TenantSqlTransaction::run($db, $scope, function () use ($db, $scope, $postId): void {
            $db->table('social.feed_post_meta')->insert([
                'post_id' => $postId,
                'company_id' => $scope->scopeId,
                'surface_kind' => 'company.feed',
                'surface_target_id' => $scope->scopeId,
                'kind' => 'announcement',
                'requires_ack' => true,
                'author_id' => $scope->actorId,
            ]);
            $db->table('social.feed_announcement_targets')->insert([
                'post_id' => $postId,
                'company_id' => $scope->scopeId,
                'user_id' => $scope->actorId,
                'status' => 'pending',
            ]);
        });

        $request = new ErasureRequest(Uuid::uuid7()->toString(), $scope->actorId, 'user', 'anonymize_business_context');
        $jobs = new PgErasureJobs($db);
        $id = $jobs->submit($scope, $request)['id'];
        $lease = Uuid::uuid7()->toString();
        self::assertNotNull($jobs->claim($scope, $id, $lease));
        $jobs->checkpoint($scope, $id, $lease, ['phase' => 4]);

        $worker = $this->workerDatabase()->connection('pgsql');
        $system = $this->systemScope($scope);
        $workerJobs = new PgErasureJobs($worker);
        $feedErasure = new LocalFeedSubjectErasure($worker);
        $job = $workerJobs->claim($system, $id, $lease);
        self::assertNotNull($job);
        $checkpoint = [];
        do {
            $checkpoint = $feedErasure->purgeBatch(
                $system,
                $id,
                $job['subject_id'],
                $job['subject_type'],
                $job['erasure_mode'],
                $lease,
                $job['held_artifacts'] ?? [],
                $checkpoint ?? [],
                1,
            );
        } while ($checkpoint !== null);

        TenantSqlTransaction::readOnly($db, $scope, function () use ($db, $scope, $postId): void {
            self::assertFalse($db->table('social.feed_announcement_targets')
                ->where('post_id', $postId)
                ->where('user_id', $scope->actorId)
                ->exists());
        });
    }

    private function scope(): ScopeContext
    {
        $row = $this->runtimeConnection()->selectOne('SELECT protocol, owner_id, resource_ref, incarnation, recovery_generation
            FROM public.tenant_binding WHERE singleton');
        self::assertNotNull($row);

        return AuditFixture::scope(new TenantBindingExpectation(
            $row->resource_ref, $row->incarnation, $row->recovery_generation, $row->protocol, $row->owner_id),
            Uuid::uuid7()->toString());
    }

    private function systemScope(ScopeContext $scope): ScopeContext
    {
        return new ScopeContext('flexcrm', $scope->accountId, $scope->incarnation, $scope->scopeId, ScopeMode::System,
            [], null, null, $scope->searchPath, scopeGucNoun: 'company', binding: $scope->binding);
    }

    private function workerDatabase(): DatabaseManager
    {
        $password = getenv('FLEXCRM_DB_PASSWORD_COMMS_SOCIAL_WORKER');
        self::assertIsString($password, 'Set the Comms worker password for the isolated test database.');
        $config = array_replace($this->runtimeConnection()->getConfig(), [
            'url' => null, 'username' => 'comms_social_worker', 'password' => $password,
        ]);
        $container = new Container();
        $container->instance('config', new Repository(['database' => ['connections' => ['pgsql' => $config]]]));
        $manager = new DatabaseManager($container, new ConnectionFactory($container));
        $this->app->make(LaravelDestructiveGuard::class)->assertOwned($manager->connection('pgsql'));

        return $manager;
    }
}
