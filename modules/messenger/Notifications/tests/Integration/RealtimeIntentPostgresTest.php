<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Tests\Integration;

use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Runtime\SafeTenantRuntime;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\Messenger\Application\Ports\SpaceChatGateway;
use FlexCrm\Modules\Messenger\Application\Ports\ChatGateway;
use FlexCrm\Modules\Notifications\Application\Ports\ChannelVersions;
use FlexCrm\Modules\Notifications\Application\Ports\RealtimeSessions;
use FlexCrm\Modules\Notifications\Application\Services\RealtimeIntentWorker;
use FlexCrm\Modules\Notifications\Contracts\RealtimeChannelNames;
use FlexCrm\Modules\Notifications\Contracts\RealtimeBroker;
use FlexCrm\Modules\Notifications\Infrastructure\Repositories\PgChannelVersions;
use FlexCrm\Modules\Notifications\Infrastructure\Repositories\PgRealtimeIntents;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\Group;
use Ramsey\Uuid\Uuid;

require_once __DIR__.'/NotificationDatabaseTestCase.php';

#[Group('postgres')]
final class RealtimeIntentPostgresTest extends NotificationDatabaseTestCase
{
    public function testBoundWorkerReadsOrdinaryChannelVersionWithoutMembershipAccess(): void
    {
        $db = $this->runtimeConnection();
        $marker = $db->selectOne('SELECT account_id, incarnation, recovery_generation FROM public.tenant_binding WHERE singleton');
        $account = $marker->account_id;
        $actor = Uuid::uuid7()->toString();
        $member = Uuid::uuid7()->toString();
        $project = Uuid::uuid7()->toString();
        $base = $this->scope($actor, $account);
        $scope = new ScopeContext($base->gucPrefix, $base->accountId, $base->incarnation, $base->scopeId,
            $base->scopeMode, $base->visibleScopeIds, $base->actorId, $base->activeRoleId,
            SchemaSearchPath::from(['messenger', 'comms', 'social', 'audit', 'integration', 'ext', 'pg_temp']),
            scopeGucNoun: $base->scopeGucNoun, binding: $base->binding);
        $system = $this->scope(null, $account);
        $channel = TenantSqlTransaction::run($db, $scope, function () use ($db, $scope, $actor, $member, $project): string {
            $channel = $this->app->make(ChatGateway::class)->createChannel($actor, 'team_private', 'Version fixture', [$member], $project);
            $db->table('messenger.channel_scopes')->insert([
                'company_id'=>$scope->scopeId,'chatom_channel_id'=>$channel,'visibility_scope'=>'company_private',
                'channel_kind'=>'team_private','created_by'=>$actor,'project_id'=>$project,
            ]);
            self::assertGreaterThan(0, $db->table('messenger.chatom_msg_members')->where('channel_id',$channel)->count());
            return $channel;
        });
        $workerDatabase = $this->workerDatabase();
        $worker = $workerDatabase->connection('pgsql');
        $versions = new PgChannelVersions($workerDatabase);
        self::assertFalse((bool)$worker->scalar("SELECT has_any_column_privilege('messenger.chatom_msg_members','SELECT')"));
        self::assertFalse((bool)$worker->scalar("SELECT has_table_privilege('messenger.chatom_msg_messages','SELECT')"));
        self::assertSame(1, TenantSqlTransaction::run($worker, $system, fn () => $versions->current('msg', $channel)));
        self::assertSame(1, TenantSqlTransaction::run($worker, $system, fn () => $versions->current('msg', $channel, lock: true)));
        $routine = 'SELECT messenger.read_realtime_channel_version_v1(?,?::uuid,?::uuid,?,?,false)';
        foreach ([[$worker,$system,Uuid::uuid7()->toString(),$marker->incarnation,$marker->recovery_generation],
                  [$worker,$system,$account,'stale',$marker->recovery_generation],
                  [$worker,$system,$account,$marker->incarnation,'stale'],
                  [$worker,$scope,$account,$marker->incarnation,$marker->recovery_generation],
                  [$db,$scope,$account,$marker->incarnation,$marker->recovery_generation]] as [$connection,$context,$id,$incarnation,$generation]) {
            try {
                TenantSqlTransaction::run($connection, $context, fn () => $connection->scalar($routine, ['msg',$channel,$id,$incarnation,$generation]));
                self::fail('Unbound channel version lookup was allowed.');
            } catch (QueryException $error) {
                self::assertSame('42501', $error->errorInfo[0]);
            }
        }
        TenantSqlTransaction::run($db, $scope, fn () => $db->table('messenger.channel_scopes')->where('chatom_channel_id',$channel)->update(['acl_version'=>2]));
        self::assertSame(2, TenantSqlTransaction::run($worker, $system, fn () => $versions->current('msg', $channel)));
    }

    public function testTheDatabaseFencesPendingAndUncertainIntentsAfterRotation(): void
    {
        $db = $this->runtimeConnection();
        $account = Uuid::uuid7()->toString();
        $actor = Uuid::uuid7()->toString();
        $recipient = Uuid::uuid7()->toString();
        $scope = $this->scope($actor, $account);
        $system = $this->scope(null, $account);
        $entity = Uuid::uuid7()->toString();
        $uncertain = Uuid::uuid7()->toString();
        $pending = Uuid::uuid7()->toString();
        $workerDatabase = $this->workerDatabase();
        $workerConnection = $workerDatabase->connection('pgsql');
        $intents = new PgRealtimeIntents($workerDatabase,
            new SafeTenantRuntime(new ConnectionHygiene($workerDatabase), new TenantSqlGuard()),
            new PgChannelVersions($workerDatabase));
        $channel = TenantSqlTransaction::run($db, $scope, function () use ($db, $actor, $recipient, $scope, $entity): string {
            $channel = $this->app->make(SpaceChatGateway::class)->createEntityChannel($actor);
            $db->table('messenger.msg_entity_channels')->insert([
                'company_id' => $scope->scopeId, 'entity_type' => 'task', 'entity_id' => $entity, 'chatom_channel_id' => $channel,
            ]);
            $db->table('messenger.msg_entity_subscriptions')->insert([
                'company_id' => $scope->scopeId, 'chatom_channel_id' => $channel, 'user_id' => $recipient,
                'subscription_reason' => 'watcher',
            ]);

            return $channel;
        });
        $post = fn (string $message) => TenantSqlTransaction::run($db, $scope, fn () => $db->table('messenger.msg_search_index')->insert([
            'message_id' => $message, 'company_id' => $scope->scopeId, 'space_key' => 'entity_discussions',
            'chatom_channel_id' => $channel, 'entity_type' => 'task', 'entity_id' => $entity, 'sender_id' => $actor,
            'visibility_scope' => 'entity', 'message_visibility' => 'internal_team',
            'body_normalized' => 'Private message', 'message_created_at' => now(),
        ]));
        $rows = fn () => TenantSqlTransaction::readOnly($workerConnection, $system,
            fn () => $workerConnection->table('messenger.msg_realtime_publish_intents')->get());

        $post($uncertain);
        $claim = $intents->claim($system, false, false);
        self::assertNotNull($claim);
        self::assertSame($uncertain, $claim->sourceEvent);
        self::assertSame(1, $claim->version);
        TenantSqlTransaction::run($workerConnection, $system, fn () => $workerConnection
            ->table('messenger.msg_realtime_publish_intents')->where('id', $claim->id)
            ->update(['lease_expires_at' => now()->subSecond()]));
        self::assertSame(1, $intents->expireLeases($system));
        self::assertSame('uncertain', $rows()->firstWhere('id', $claim->id)->status);
        self::assertNull($rows()->firstWhere('id', $claim->id)->lease_token);
        self::assertNull($intents->claim($system, false, false));

        $post($pending);
        $rotator = $this->app->make(DatabaseManager::class)->connectUsing('comms-rotator', $db->getConfig());
        $rotate = static function () use ($rotator, $scope, $channel): void {
            TenantSqlTransaction::run($rotator, $scope, static function () use ($rotator, $channel): void {
                $rotator->statement("SET LOCAL lock_timeout = '100ms'");
                $channelRow = $rotator->table('messenger.msg_entity_channels')->where('chatom_channel_id', $channel);
                self::assertNotNull((clone $channelRow)->lockForNoKeyUpdate()->first());
                self::assertSame(1, $channelRow->update(['acl_version' => 2]));
            });
        };
        $versions = $this->app->make(ChannelVersions::class);
        TenantSqlTransaction::run($db, $scope, function () use ($versions, $channel, $rotate): void {
            self::assertSame(1, $versions->current('ent', $channel, lock: true));
            try {
                $rotate();
                self::fail('The ACL update acquired a lock while the message version was held FOR SHARE.');
            } catch (QueryException $error) {
                self::assertSame('55P03', $error->errorInfo[0]);
            }
        });
        $rotate();

        $names = $this->app->make(RealtimeChannelNames::class);
        $publisher = $this->createMock(RealtimeBroker::class);
        $publisher->expects(self::once())->method('publish')
            ->with(['private-'.$names->versioned(str_replace('-', '', $account), 'ent', $channel, 1)], 'comms.channel.rotated', []);
        $worker = new RealtimeIntentWorker($intents, $this->createStub(RealtimeSessions::class), $names, $publisher);
        self::assertTrue($worker->process($system, reconcile: true));
        self::assertTrue($worker->process($system));
        self::assertTrue($worker->process($system));
        self::assertFalse($worker->process($system));
        self::assertSame('expired_stale', $rows()->firstWhere('source_event_id', $uncertain)->status);
        self::assertSame('expired_stale', $rows()->firstWhere('source_event_id', $pending)->status);
        $rotation = $rows()->firstWhere('event_name', 'comms.channel.rotated');
        self::assertSame('published', $rotation->status);
        self::assertSame('{}', $rotation->payload);

        TenantSqlTransaction::run($db, $scope, function () use ($db, $channel, $scope, $actor, $pending): void {
            $db->table('messenger.msg_entity_subscriptions')->where('chatom_channel_id', $channel)->update([
                'binding_state' => 'revoked', 'is_following' => false, 'last_acl_version' => 2,
            ]);
            $db->table('messenger.msg_realtime_publish_intents')->insert([
                'account_id' => $scope->accountId, 'company_id' => $scope->scopeId, 'source_event_id' => $pending,
                'recipient_id' => $actor, 'disposition' => 'clear', 'event_name' => 'comms.session.revoked',
            ]);
        });
        $all = $rows();
        self::assertSame('clear', $all->firstWhere('recipient_id', $recipient)->disposition);
        self::assertEqualsCanonicalizing(['clear', 'deliver'], $all->where('source_event_id', $pending)->pluck('disposition')->all());
    }
}
