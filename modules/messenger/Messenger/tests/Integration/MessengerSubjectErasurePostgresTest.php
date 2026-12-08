<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Tests\Integration;

use Chatom\Messages\Exceptions\MessageRejectedException;
use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Scope\{SchemaSearchPath, ScopeContext, ScopeMode, TenantBindingExpectation};
use FlexChassis\Testing\ServiceComponentTestCase;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\Infrastructure\Erasure\MessengerSubjectErasureHandler;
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
