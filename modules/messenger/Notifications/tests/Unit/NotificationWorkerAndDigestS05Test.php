<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Tests\Unit;

use FlexChassis\Kernel\Scope\{SchemaSearchPath, ScopeContext, ScopeMode, TenantBindingExpectation};
use FlexChassis\Runtime\ConnectionHygiene;
use FlexCrm\Modules\Notifications\Application\Ports\Notifications;
use FlexCrm\Modules\Notifications\Application\Services\DigestDeliveryPipeline;
use FlexCrm\Modules\Notifications\Contracts\DigestMailer;
use FlexCrm\Modules\Notifications\Infrastructure\Outbox\NotificationOutboxWorker;
use Illuminate\Database\{Connection, DatabaseManager};
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use RuntimeException;

final class NotificationWorkerAndDigestS05Test extends TestCase
{
    public function testOutboxWorkerUses150LimitAndZeroPauseOnFullBatchAnd50To500JitterOnEmpty(): void
    {
        self::assertSame(150, NotificationOutboxWorker::BATCH_LIMIT);
        self::assertSame(0, NotificationOutboxWorker::nextDelayMs(150));
        self::assertSame(0, NotificationOutboxWorker::nextDelayMs(200));

        $emptyDelay = NotificationOutboxWorker::nextDelayMs(0, static fn (int $min, int $max): int => $max);
        self::assertSame(500, $emptyDelay);
        $minDelay = NotificationOutboxWorker::nextDelayMs(0, static fn (int $min, int $max): int => $min);
        self::assertSame(50, $minDelay);
    }

    public function testDigestPipelineSuppressesEmptyAfterScrubAndRetainsUncertainOnMailerFailure(): void
    {
        self::assertStringContainsString('notifications.ntf_email_intents', DigestDeliveryPipeline::INTENTS_DDL);
        self::assertStringContainsString("'suppressed_empty'", DigestDeliveryPipeline::INTENTS_DDL);

        $account = Uuid::uuid7()->toString();
        $company = Uuid::uuid7()->toString();
        $actor = Uuid::uuid7()->toString();
        $revokedChannel = Uuid::uuid7()->toString();
        $scope = new ScopeContext(
            'flexcrm',
            $account,
            'inc-1',
            $company,
            ScopeMode::System,
            [$company],
            $actor,
            null,
            SchemaSearchPath::from(['notifications', 'ext', 'pg_temp']),
            verifyBinding: true,
            scopeGucNoun: 'company',
            binding: new TenantBindingExpectation($account, 'inc-1', '1'),
        );

        $db = $this->createStub(Connection::class);
        $db->method('transactionLevel')->willReturn(0);
        $db->method('transaction')->willReturnCallback(static fn (callable $work): mixed => $work());
        $db->method('select')->willReturn([(object) ['id' => $revokedChannel]]);
        $db->method('insert')->willReturn(true);
        $states = [];
        $db->method('update')->willReturnCallback(static function (string $sql, array $bindings) use (&$states): int {
            if (str_contains($sql, "SET state = 'uncertain'")) {
                $states[] = 'uncertain';
            }

            return 1;
        });

        $dbManager = $this->createStub(DatabaseManager::class);
        $dbManager->method('connection')->willReturn($db);
        $dbManager->method('getConnections')->willReturn([$db]);

        $notifications = $this->createMock(Notifications::class);
        $notifications->method('dueDigest')->willReturn([
            (object) [
                'id' => Uuid::uuid7()->toString(),
                'recipient_id' => $actor,
                'entity_id' => $revokedChannel,
                'latest_source_event_id' => Uuid::uuid7()->toString(),
                'category' => 'comments',
            ],
        ]);
        $notifications->expects(self::never())->method('markEmailed');

        $mailer = $this->createMock(DigestMailer::class);
        $mailer->expects(self::never())->method('deliver');

        $pipeline = new DigestDeliveryPipeline($dbManager, $notifications, $mailer, new ConnectionHygiene($dbManager));
        $result = $pipeline->run($scope);
        self::assertSame('suppressed_empty', $result['state']);
        self::assertSame(0, $result['emailed']);

        $activeNotifications = $this->createStub(Notifications::class);
        $activeNotifications->method('dueDigest')->willReturn([
            (object) [
                'id' => Uuid::uuid7()->toString(),
                'recipient_id' => $actor,
                'entity_id' => Uuid::uuid7()->toString(),
                'latest_source_event_id' => Uuid::uuid7()->toString(),
                'category' => 'comments',
            ],
        ]);
        $failingMailer = $this->createStub(DigestMailer::class);
        $failingMailer->method('deliver')->willThrowException(new RuntimeException('SMTP timeout'));

        $uncertain = (new DigestDeliveryPipeline($dbManager, $activeNotifications, $failingMailer, new ConnectionHygiene($dbManager)))->run($scope);
        self::assertSame('uncertain', $uncertain['state']);
        self::assertSame(['uncertain'], $states);
    }
}
