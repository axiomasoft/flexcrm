<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Tests\Integration;

use Chatom\Messages\Exceptions\MessageRejectedException;
use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Scope\{SchemaSearchPath, ScopeContext, ScopeMode, TenantBindingExpectation};
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Testing\ServiceComponentTestCase;
use FlexChassis\Wire\Signing\{WireContext, WireHeaderConfig};
use FlexChassis\Wire\{WireOperation, WireProtocol, WireResponse};
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\Infrastructure\Erasure\MessengerSubjectErasureHandler;
use FlexCrm\Modules\Messenger\Presentation\Wire\MessengerErasureWireController;
use FlexCrm\Modules\Messenger\Tests\Support\AccessFixture;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use LogicException;
use PHPUnit\Framework\Attributes\Group;
use Ramsey\Uuid\Uuid;

require_once dirname(__DIR__).'/Support/AccessFixture.php';

#[Group('postgres')]
final class MessengerSubjectErasurePostgresTest extends ServiceComponentTestCase
{
    public function testFullPurgePersistsOneReceiptAndLeavesTheOtherCompanyMessage(): void
    {
        $db = $this->runtimeConnection();
        self::assertGreaterThanOrEqual(190000, (int) $db->scalar('SHOW server_version_num'));
        $companyA = $this->scope($db, AccessFixture::COMPANY_A, ScopeMode::Scoped);
        $companyB = $this->scope($db, AccessFixture::COMPANY_B, ScopeMode::Scoped);
        $systemA = $this->scope($db, AccessFixture::COMPANY_A, ScopeMode::System);
        $systemB = $this->scope($db, AccessFixture::COMPANY_B, ScopeMode::System);
        $subject = Uuid::uuid7()->toString();
        $job = Uuid::uuid7()->toString();
        $messageA = $this->seedMessage($db, $companyA, $subject);
        $messageB = $this->seedMessage($db, $companyB, $subject);

        $handler = $this->handler($companyA);

        self::assertNull($handler->getStatus($systemA, $job));

        $receipt = $handler->purgeSubject($systemA, $job, $subject, 'external_contact', 'full_purge');
        self::assertSame($job, $receipt['erasure_job_id']);
        self::assertSame('completed', $receipt['status']);
        self::assertSame(1, $receipt['redacted_count']);
        self::assertFalse($receipt['replayed']);
        self::assertSame([
            'erasure_job_id' => $job,
            'status' => 'completed',
            'redacted_count' => 1,
        ], $handler->getStatus($systemA, $job));
        self::assertNull($handler->getStatus($systemB, $job));

        self::assertSame(
            array_replace($receipt, ['replayed' => true]),
            $handler->purgeSubject($systemA, $job, $subject, 'external_contact', 'full_purge'),
        );
        self::assertNull($this->messageSender($db, $companyA, $messageA));
        self::assertSame($subject, $this->messageSender($db, $companyB, $messageB));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('already bound to another request');
        $handler->purgeSubject($systemA, $job, Uuid::uuid7()->toString(), 'external_contact', 'full_purge');
    }

    public function testChatomCustodyVetoLeavesTheMessageAndJobRecoverable(): void
    {
        $db = $this->runtimeConnection();
        $company = $this->scope($db, AccessFixture::COMPANY_A, ScopeMode::Scoped);
        $system = $this->scope($db, AccessFixture::COMPANY_A, ScopeMode::System);
        $subject = Uuid::uuid7()->toString();
        $job = Uuid::uuid7()->toString();
        $attachment = Uuid::uuid7()->toString();
        $pointer = 'vaulter:'.Uuid::uuid7().':'.Uuid::uuid7().':'.str_repeat('a', 64);
        $message = $this->seedMessage($db, $company, $subject);
        TenantSqlTransaction::run($db, $company, function () use ($db, $attachment, $pointer, $message): void {
            $db->insert(
                "INSERT INTO messenger.chatom_msg_attachments
                    (id, message_id, channel_id, type, url, size_bytes, storage_driver)
                    SELECT ?, id, channel_id, 'document', ?, 100, 'vaulter_pointer'
                    FROM messenger.chatom_msg_messages WHERE id = ?",
                [$attachment, $pointer, $message],
            );
        });
        $handler = $this->handler($company);

        try {
            $handler->purgeSubject($system, $job, $subject, 'external_contact', 'full_purge');
            self::fail('Chatom allowed a full purge of a custodied attachment.');
        } catch (MessageRejectedException) {
            self::assertSame([
                'erasure_job_id' => $job,
                'status' => 'running',
                'redacted_count' => 0,
            ], $handler->getStatus($system, $job));
            self::assertSame($subject, $this->messageSender($db, $company, $message));
            self::assertSame($pointer, TenantSqlTransaction::readOnly(
                $db,
                $company,
                fn (): ?string => $db->table('messenger.chatom_msg_attachments')->where('id', $attachment)->value('url'),
            ));
        }
    }

    public function testWireHttpRouteExternalContactFullPurgeReplayIsolationCustodyVetoAndUserFailClosed(): void
    {
        $db = $this->runtimeConnection();
        $companyA = $this->scope($db, AccessFixture::COMPANY_A, ScopeMode::Scoped);
        $companyB = $this->scope($db, AccessFixture::COMPANY_B, ScopeMode::Scoped);
        $subject = Uuid::uuid7()->toString();
        $job = Uuid::uuid7()->toString();
        $messageA = $this->seedMessage($db, $companyA, $subject);
        $messageB = $this->seedMessage($db, $companyB, $subject);

        $keyDir = sys_get_temp_dir().'/msg-erasure-wire-'.bin2hex(random_bytes(8));
        self::assertTrue(mkdir($keyDir, 0700));
        $savedEnv = [];
        $setEnv = static function (string $key, string $value) use (&$savedEnv): void {
            if (!array_key_exists($key, $savedEnv)) {
                $savedEnv[$key] = getenv($key);
            }
            putenv($key.'='.$value);
            $_ENV[$key] = $_SERVER[$key] = $value;
        };

        try {
            foreach (['feed', 'messenger'] as $cell) {
                $ring = json_encode(['active' => 'k1', 'keys' => ['k1' => base64_encode(random_bytes(32))]], JSON_THROW_ON_ERROR);
                self::assertSame(strlen($ring), file_put_contents($keyDir.'/'.$cell.'.json', $ring));
            }
            $setEnv('AUDIT_ACCOUNT_ID', $companyA->accountId);
            $setEnv('AUDIT_TENANT_INCARNATION', $companyA->incarnation);
            $setEnv('AUDIT_TENANT_RESOURCE_REF', (string) $companyA->binding?->resourceRef);
            $setEnv('AUDIT_TENANT_RECOVERY_GENERATION', (string) $companyA->binding?->recoveryGeneration);
            $setEnv('MESSENGER_WIRE_KEY_DIR', $keyDir);
            config([
                'messenger.wire_key_directory' => $keyDir,
                'runtime.tenant_binding' => [
                    'account_id' => $companyA->accountId,
                    'incarnation' => $companyA->incarnation,
                    'resource_ref' => (string) $companyA->binding?->resourceRef,
                    'recovery_generation' => (string) $companyA->binding?->recoveryGeneration,
                ],
            ]);

            $sender = new WireProtocol(
                new WireHeaderConfig('FlexCrm', 'feed', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central', 'Context-Sig', 'company_id', 'company_mode'),
                new MountedWireKeys(new FileSecrets($keyDir)),
            );
            $makeContext = static fn (ScopeContext $s): WireContext => WireContext::fromClaims([
                'account_id' => $s->accountId,
                'incarnation' => $s->incarnation,
                'company_id' => $s->scopeId,
                'company_mode' => 'scoped',
                'actor_id' => $s->actorId,
                'active_role_id' => $s->activeRoleId,
                'active_role_slug' => 'company_owner',
                'role_revision' => 1,
                'policy_epoch' => 1,
                'access_epoch' => 1,
                'org_epoch' => 1,
                'issuer_cell' => 'feed',
                'audience_cell' => 'messenger',
                'issued_at_unix_ms' => time() * 1000,
                'nonce' => bin2hex(random_bytes(16)),
                'hop_count' => 0,
            ], $sender->headers);

            $dispatch = function (WireOperation $op, ScopeContext $s, string $opId, ?string $idemKey, string $body) use ($sender, $makeContext): \FlexChassis\Wire\WireResult {
                $req = $sender->request($op, $makeContext($s), $opId, $idemKey, $body, 10_000, '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01');
                $http = $this->call($req->method, $req->path, server: $this->transformHeadersToServerVars($req->headers), content: $req->body);
                if ($http->getStatusCode() >= 500 && $http->getStatusCode() !== 501) {
                    self::fail('Unexpected HTTP '.$http->getStatusCode().': '.$http->getContent());
                }

                return $sender->verifyResponse($req, 'messenger', new WireResponse($http->getStatusCode(), $http->headers->all(), (string) $http->getContent()))->result;
            };

            $purgeOp = new WireOperation(MessengerErasureWireController::PURGE_OPERATION, 'POST', MessengerErasureWireController::PURGE_PATH);
            $payload = json_encode([
                'erasure_job_id' => $job,
                'subject_id' => $subject,
                'subject_type' => 'external_contact',
                'erasure_mode' => 'full_purge',
            ], JSON_THROW_ON_ERROR);

            // 1. First POST executes external_contact/full_purge through real HTTP Wire route
            $first = $dispatch($purgeOp, $companyA, $job, $job, $payload);
            self::assertSame(200, $first->status, json_encode($first->problem ?? $first->data));
            self::assertSame('messenger', $first->data?->cell);
            self::assertSame($job, $first->data?->operation_id);
            self::assertSame('completed', $first->data?->status);
            self::assertSame(['chatom_msg', 'chatom_ent', 'chatom_omni'], $first->data?->spaces_checked);
            self::assertNull($this->messageSender($db, $companyA, $messageA));
            self::assertSame($subject, $this->messageSender($db, $companyB, $messageB));

            // 2. Replay with same idempotency key returns identical result
            $replay = $dispatch($purgeOp, $companyA, $job, $job, $payload);
            self::assertSame(200, $replay->status);
            self::assertSame('completed', $replay->data?->status);
            self::assertSame($job, $replay->data?->operation_id);

            // 3. GET status returns completed for companyA and 404 for companyB
            $statusOp = new WireOperation(MessengerErasureWireController::STATUS_OPERATION, 'GET', '/internal/v1/messenger/erasure/'.$job, mutation: false);
            $statusA = $dispatch($statusOp, $companyA, Uuid::uuid7()->toString(), null, '');
            self::assertSame(200, $statusA->status);
            self::assertSame('messenger', $statusA->data?->cell);
            self::assertSame($job, $statusA->data?->operation_id);
            self::assertSame('completed', $statusA->data?->status);

            $statusB = $dispatch($statusOp, $companyB, Uuid::uuid7()->toString(), null, '');
            self::assertSame(404, $statusB->status);

            // 4. Custody veto over Wire returns signed 423 and preserves attachment + message
            $vetoSubject = Uuid::uuid7()->toString();
            $vetoJob = Uuid::uuid7()->toString();
            $vetoMsg = $this->seedMessage($db, $companyA, $vetoSubject);
            $attachment = Uuid::uuid7()->toString();
            $pointer = 'vaulter:'.Uuid::uuid7().':'.Uuid::uuid7().':'.str_repeat('b', 64);
            TenantSqlTransaction::run($db, $companyA, static function () use ($db, $attachment, $pointer, $vetoMsg): void {
                $db->insert(
                    "INSERT INTO messenger.chatom_msg_attachments
                        (id, message_id, channel_id, type, url, size_bytes, storage_driver)
                        SELECT ?, id, channel_id, 'document', ?, 100, 'vaulter_pointer'
                        FROM messenger.chatom_msg_messages WHERE id = ?",
                    [$attachment, $pointer, $vetoMsg],
                );
            });
            $vetoRes = $dispatch($purgeOp, $companyA, $vetoJob, $vetoJob, json_encode([
                'erasure_job_id' => $vetoJob,
                'subject_id' => $vetoSubject,
                'subject_type' => 'external_contact',
                'erasure_mode' => 'full_purge',
            ], JSON_THROW_ON_ERROR));
            self::assertSame(423, $vetoRes->status);
            self::assertSame($vetoSubject, $this->messageSender($db, $companyA, $vetoMsg));
            self::assertSame($pointer, TenantSqlTransaction::readOnly(
                $db,
                $companyA,
                fn (): ?string => $db->table('messenger.chatom_msg_attachments')->where('id', $attachment)->value('url'),
            ));

            // 5. user/full_purge over Wire fails closed with 501 until owner boundaries are agreed
            $userJob = Uuid::uuid7()->toString();
            $userRes = $dispatch($purgeOp, $companyA, $userJob, $userJob, json_encode([
                'erasure_job_id' => $userJob,
                'subject_id' => Uuid::uuid7()->toString(),
                'subject_type' => 'user',
                'erasure_mode' => 'full_purge',
            ], JSON_THROW_ON_ERROR));
            self::assertSame(501, $userRes->status);
        } finally {
            foreach ($savedEnv as $key => $previous) {
                if ($previous === false) {
                    putenv($key);
                    unset($_ENV[$key], $_SERVER[$key]);
                } else {
                    putenv($key.'='.$previous);
                    $_ENV[$key] = $_SERVER[$key] = $previous;
                }
            }
            if (is_dir($keyDir)) {
                foreach (glob($keyDir.'/*.json') ?: [] as $file) {
                    unlink($file);
                }
                rmdir($keyDir);
            }
        }
    }

    private function handler(ScopeContext $company): MessengerSubjectErasureHandler
    {
        $request = Request::create('/internal/v1/messenger/erasure/purge-subject', 'POST');
        $request->attributes->set(MessengerAccess::class, new MessengerAccess($company, false, []));
        $this->app->instance('request', $request);

        return $this->app->make(MessengerSubjectErasureHandler::class);
    }

    private function scope(Connection $db, string $company, ScopeMode $mode): ScopeContext
    {
        $binding = $db->selectOne('SELECT protocol, owner_id, resource_ref, incarnation, recovery_generation FROM public.tenant_binding WHERE singleton');
        self::assertNotNull($binding);
        self::assertStringStartsWith('account:', $binding->resource_ref);

        return new ScopeContext(
            'flexcrm', substr($binding->resource_ref, strlen('account:')), $binding->incarnation, $company, $mode, [$company],
            AccessFixture::ACTOR, AccessFixture::ROLE,
            SchemaSearchPath::from(['messenger', 'notifications', 'integration', 'ext', 'pg_temp']),
            scopeGucNoun: 'company',
            binding: new TenantBindingExpectation(
                $binding->resource_ref, $binding->incarnation, $binding->recovery_generation,
                $binding->protocol, $binding->owner_id,
            ),
        );
    }

    private function seedMessage(Connection $db, ScopeContext $scope, string $subject): string
    {
        $channel = Uuid::uuid7()->toString();
        $message = Uuid::uuid7()->toString();

        TenantSqlTransaction::run($db, $scope, function () use ($db, $scope, $subject, $channel, $message): void {
            $db->insert(
                "INSERT INTO messenger.chatom_msg_channels (id, type, created_by_type, created_by_id)
                    VALUES (?, 'team_public', 'user', ?)",
                [$channel, $scope->actorId],
            );
            $db->insert(
                "INSERT INTO messenger.msg_channel_scopes
                    (chatom_channel_id, company_id, visibility_scope, channel_kind, created_by)
                    VALUES (?, ?, 'company_public', 'team_public', ?)",
                [$channel, $scope->scopeId, $scope->actorId],
            );
            $db->insert(
                "INSERT INTO messenger.chatom_msg_messages
                    (id, channel_id, position, position_source, sender_type, sender_id, type, status)
                    VALUES (?, ?, 1, 'commit', 'external_contact', ?, 'regular', 'sent')",
                [$message, $channel, $subject],
            );
        });

        return $message;
    }

    private function messageSender(Connection $db, ScopeContext $scope, string $message): ?string
    {
        return TenantSqlTransaction::readOnly(
            $db,
            $scope,
            fn (): ?string => $db->table('messenger.chatom_msg_messages')->where('id', $message)->value('sender_id'),
        );
    }
}
