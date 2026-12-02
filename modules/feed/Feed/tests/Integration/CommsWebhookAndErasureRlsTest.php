<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Tests\Integration;

use FlexChassis\Kernel\Database\TenantSqlTransaction;
use Chatom\Messages\Contracts\Messages;
use FlexChassis\Kernel\Ports\TariffGatePort;
use FlexChassis\Kernel\Scope\{ScopeContext, ScopeMode};
use FlexChassis\Outbox\Consumer\FencedConsumer;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexChassis\Runtime\{ConnectionHygiene, FileSecrets, QueueContextBoundary, QueueRegistry};
use FlexChassis\Testing\LaravelDestructiveGuard;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Testing\{ContractDouble, DoubleServer};
use FlexChassis\Wire\Tests\Support\WireFixture;
use FlexChassis\Wire\{WireOperation, WireResult};
use FlexCrm\Modules\Audit\Application\Webhooks\Actions\DeliverOutboundWebhookJob;
use FlexCrm\Modules\Audit\Application\Webhooks\Ports\WebhookSecretCipher;
use FlexCrm\Modules\Audit\Application\Webhooks\Services\WebhookSignature;
use FlexCrm\Modules\Audit\Infrastructure\Webhooks\{OutboundWebhookOutboxConsumer, OutboundWebhookProjection, WireProxymaWebhookDelivery};
use FlexCrm\Modules\Audit\Infrastructure\Webhooks\Repositories\{PgWebhookDeliveryStore, PgWebhookFanoutStore};
use FlexCrm\Modules\Messenger\Application\Erasure\ErasureRequest;
use FlexCrm\Modules\Messenger\Application\Erasure\Services\SubjectErasureOrchestrator;
use FlexCrm\Modules\Messenger\Infrastructure\Erasure\Repositories\{PgErasureContent, PgErasureJobs};
use FlexCrm\Modules\Messenger\Application\Ports\SpaceChatGateway;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\DatabaseManager;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Testing\ServiceComponentTestCase;
use FlexCrm\Modules\Audit\Tests\Support\AuditFixture;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\Group;
use Ramsey\Uuid\Uuid;

require_once dirname(__DIR__, 5).'/packages/wire/tests/Support/WireFixture.php';
require_once dirname(__DIR__, 3).'/Audit/tests/Support/AuditFixture.php';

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
            $event = $writer->buildEnvelope($eventId, 'comms.entity_discussion.created', 'comms', 'intra_account',
                $scope->accountId, $scope->scopeId, 'company', $scope->scopeId, 'human', $scope->actorId, $scope->activeRoleId,
                'test:'.$eventId, 1, 1, WireFixture::TRACE, ['internal_note' => 'private']);
            self::assertSame($eventId, $writer->write($runtime, $event, [OutboundWebhookOutboxConsumer::CONSUMER])->eventId);
        });

        $fixture = new WireFixture();
        $identity = $fixture->context(['issuer_cell' => 'comms', 'audience_cell' => 'ai',
            'account_id' => $scope->accountId, 'company_id' => $scope->scopeId]);
        $operation = new WireOperation(WireProxymaWebhookDelivery::OPERATION, 'POST', WireProxymaWebhookDelivery::PATH);
        $observed = false;
        $double = new ContractDouble(new DoubleServer($fixture->protocol('ai'), $operation,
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
            new WireProxymaWebhookDelivery(new WireClient($fixture->protocol('comms'), $double, $worker->getConnections(...)), $identity),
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

    public function testErasureChunksRedactPersistedMessagesAndRemoveSubjectSubscriptions(): void
    {
        $scope = $this->scope();
        $db = $this->runtimeConnection();
        $otherActor = Uuid::uuid7()->toString();
        $entity = Uuid::uuid7()->toString();
        [$message, $otherMessage] = TenantSqlTransaction::run($db, $scope, function () use ($db, $scope, $otherActor, $entity): array {
            $chat = $this->app->make(SpaceChatGateway::class);
            $channel = $chat->createEntityChannel($scope->actorId);
            $db->table('comms.msg_entity_channels')->insert([
                'company_id' => $scope->scopeId, 'entity_type' => 'task', 'entity_id' => $entity, 'chatom_channel_id' => $channel,
            ]);
            $db->table('comms.msg_entity_subscriptions')->insert([
                'company_id' => $scope->scopeId, 'user_id' => $scope->actorId, 'chatom_channel_id' => $channel,
                'subscription_reason' => 'watcher',
            ]);

            return [$chat->sendToSpace('entity_discussions', $scope->actorId, $channel, 'retained business context', Uuid::uuid7()->toString())['id'],
                $chat->sendToSpace('entity_discussions', $otherActor, $channel, 'other subject', Uuid::uuid7()->toString())['id']];
        });
        $request = new ErasureRequest(Uuid::uuid7()->toString(), $scope->actorId, 'user', 'anonymize_business_context');
        $jobs = new PgErasureJobs($db);
        $id = $jobs->submit($scope, $request)['id'];
        $lease = Uuid::uuid7()->toString();
        self::assertNotNull($jobs->claim($scope, $id, $lease));
        $jobs->checkpoint($scope, $id, $lease, ['phase' => 4]);

        $worker = $this->workerDatabase()->connection('pgsql');
        $system = $this->systemScope($scope);
        $jobs = new PgErasureJobs($worker);
        $local = new PgErasureContent($worker, $this->createStub(Messages::class));
        $job = $jobs->claim($system, $id, $lease);
        self::assertNotNull($job);
        do {
            $next = $local->content($system, $job, 1);
            $job['checkpoint'] = $next;
        } while ($next !== null);
        $jobs->checkpoint($system, $id, $lease, ['phase' => 5, 'checkpoint' => []]);
        $job = $jobs->claim($system, $id, $lease);
        self::assertNotNull($job);
        do {
            $next = $local->derived($system, $job, 1);
            $job['checkpoint'] = $next;
        } while ($next !== null);

        TenantSqlTransaction::readOnly($db, $scope, function () use ($db, $scope, $message, $otherMessage, $otherActor): void {
            $retained = $db->table('comms.chatom_ent_messages')->where('id', $message)->first();
            self::assertSame(SubjectErasureOrchestrator::DELETED_USER, $retained->sender_id);
            self::assertSame('retained business context', $retained->body);
            self::assertSame($otherActor, $db->table('comms.chatom_ent_messages')->where('id', $otherMessage)->value('sender_id'));
            self::assertFalse($db->table('comms.msg_entity_subscriptions')->where('user_id', $scope->actorId)->exists());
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
