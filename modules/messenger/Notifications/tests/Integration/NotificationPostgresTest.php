<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Tests\Integration;

use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Notifications\Application\Actions\DispatchNotificationBatchHandler;
use FlexCrm\Modules\Notifications\Application\Ports\Notifications;
use PHPUnit\Framework\Attributes\Group;
use Ramsey\Uuid\Uuid;

require_once __DIR__.'/NotificationDatabaseTestCase.php';

#[Group('postgres')]
final class NotificationPostgresTest extends NotificationDatabaseTestCase
{
    public function testMandatoryFanoutSurvivesReplayAndRuntimeRlsKeepsRecipientsSeparate(): void
    {
        $db = $this->runtimeConnection();
        self::assertGreaterThanOrEqual(190000, (int) $db->scalar('SHOW server_version_num'));
        $a = $this->scope(Uuid::uuid7()->toString());
        $b = $this->scope(Uuid::uuid7()->toString());
        $event = Uuid::uuid7()->toString();
        $repo = $this->app->make(Notifications::class);

        $repo->savePreference($a, 'approval', 'daily', ['timezone' => 'UTC', 'start_minute' => 0, 'end_minute' => 1439]);
        $items = array_map(static fn (ScopeContext $scope): object => (object) [
            'source_event_id' => $event, 'recipient_id' => $scope->actorId, 'category' => 'approval',
            'is_mandatory_immediate' => true, 'coalescing_key' => 'suppress',
        ], [$a, $b]);
        $dispatch = $this->app->make(DispatchNotificationBatchHandler::class);
        $stage = fn (): int => $dispatch->handle($a->scopeId, $items);
        self::assertSame(2, TenantSqlTransaction::run($db, $a, $stage));
        self::assertSame(0, TenantSqlTransaction::run($db, $a, $stage));

        $aRow = $repo->inbox($a, null, true)['items'][0];
        $bRow = $repo->inbox($b, null, true)['items'][0];
        self::assertNotSame($aRow->id, $bRow->id);
        self::assertSame('mandatory_immediate', $aRow->urgency);
        self::assertTrue($aRow->is_mandatory_immediate);
        self::assertSame(0, $repo->markRead($a, $bRow->id));
        self::assertSame(1, $repo->markRead($a, $aRow->id));
        self::assertSame([], $repo->inbox($a, null, true)['items']);

        $hidden = TenantSqlTransaction::readOnly($db, $a,
            fn () => $db->table('notifications.ntf_notifications')->where('id', $bRow->id)->exists());
        self::assertFalse($hidden);
    }

    public function testReplayCompletesAnInterrupted500RecipientFanout(): void
    {
        $db = $this->runtimeConnection();
        $actor = Uuid::uuid7()->toString();
        $event = Uuid::uuid7()->toString();
        $scope = $this->scope($actor);
        $batch = [];
        for ($i = 0; $i < 500; ++$i) {
            $batch[] = (object) [
                'source_event_id' => $event,
                'recipient_id' => Uuid::uuid7()->toString(),
                'category' => 'requires_ack',
            ];
        }
        $dispatch = $this->app->make(DispatchNotificationBatchHandler::class);
        $deliver = fn (array $items): int => TenantSqlTransaction::run($db, $scope,
            fn () => $dispatch->handle($scope->scopeId, $items));
        $worker = $this->workerDatabase()->connection('pgsql');
        $count = fn (): int => TenantSqlTransaction::readOnly($worker, $this->scope(null),
            fn () => $worker->table('notifications.ntf_notifications')->where('source_event_id', $event)->count());

        self::assertSame(250, $deliver(array_slice($batch, 0, 250)));
        self::assertSame(250, $count());
        self::assertSame(250, $deliver($batch));
        self::assertSame(0, $deliver($batch));
        self::assertSame(500, $count());
    }
}
