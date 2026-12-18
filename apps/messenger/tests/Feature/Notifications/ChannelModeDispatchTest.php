<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Messenger;

use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Scope\{SchemaSearchPath, ScopeContext, ScopeMode, TenantBindingExpectation};
use FlexChassis\Testing\ServiceComponentTestCase;
use FlexCrm\Modules\Notifications\Application\Ports\Notifications;
use FlexCrm\Modules\Notifications\Domain\NotificationInput;
use FlexCrm\Modules\Notifications\Infrastructure\Repositories\PgNotifications;

final class ChannelModeDispatchTest extends ServiceComponentTestCase
{
    public function testLegacyOffWithEnabledChannelSurvivesSingleAndBatchAndOldReader(): void
    {
        $db = $this->runtimeConnection();
        $binding = $db->selectOne('SELECT * FROM public.tenant_binding WHERE singleton');
        $company = UuidV7::generate(); $actor = UuidV7::generate(); $role = UuidV7::generate();
        $scope = new ScopeContext('flexcrm', $binding->account_id, $binding->incarnation, $company, ScopeMode::Scoped, [$company], $actor, $role,
            SchemaSearchPath::from(['messenger', 'notifications', 'integration', 'ext']), scopeGucNoun: 'company', binding: new TenantBindingExpectation($binding->resource_ref, $binding->incarnation, $binding->recovery_generation));
        $store = $this->app->make(Notifications::class);
        $store->savePreference($scope, 'tasks', 'off', null);
        $store->saveMatrix($scope, [['category' => 'tasks', 'channel' => 'in_app', 'mode' => 'instant']], PgNotifications::matrixVersion($store->preferences($scope)), UuidV7::generate(), str_repeat('a', 64));
        $source = UuidV7::generate();
        $payload = json_encode(['source' => 'tasks', 'task_id' => UuidV7::generate(), 'title' => 'private-title'], JSON_THROW_ON_ERROR);
        TenantSqlTransaction::run($db, $scope, function () use ($db, $company, $actor, $source, $payload, $store): void {
            self::assertTrue($db->scalar('SELECT notifications.dispatch_notification_v1(?, ?, ?, ?, ?, NULL, ?::jsonb, true)', [$source, $actor, $company, 'tasks', 'ambient_digest', $payload], false));
            $item = new NotificationInput(UuidV7::generate(), $actor, 'tasks', 'ambient_digest', null, $payload);
            self::assertSame(1, $store->stageBatch($company, [$item]));
            self::assertSame(0, $store->stageBatch($company, [$item]));
            self::assertSame('off', $db->table('notifications.ntf_preferences')->where('user_id', $actor)->value('digest_mode'));
            self::assertFalse($db->getSchemaBuilder()->hasColumn('notifications.ntf_preferences', 'channel_modes'));
        });
        self::assertCount(2, $store->inbox($scope, null, false)['items']);
        $store->saveMatrix($scope, [['category' => 'tasks', 'channel' => 'in_app', 'mode' => 'off']], PgNotifications::matrixVersion($store->preferences($scope)), UuidV7::generate(), str_repeat('b', 64));
        TenantSqlTransaction::run($db, $scope, function () use ($store, $company, $actor, $payload): void {
            $item = new NotificationInput(UuidV7::generate(), $actor, 'tasks', 'ambient_digest', null, $payload);
            self::assertSame(1, $store->stageBatch($company, [$item]));
        });
        self::assertCount(2, $store->inbox($scope, null, false)['items']);
    }

    public function testRevocationAfterClaimAndUncertainTransportReconciliationUseRecipientProof(): void
    {
        $runtime = $this->runtimeConnection();
        $binding = $runtime->selectOne('SELECT * FROM public.tenant_binding WHERE singleton');
        $guard = \FlexChassis\Testing\TestGuardConfig::forPrefix('flexcrm');
        $guard->assertEnvironmentAndHost($runtime->getConfig('host'));
        $catalog = (new \FlexChassis\Testing\PostgresAdmin($runtime->getConfig('host'), (string) $runtime->getConfig('port'), $runtime->getDatabaseName(),
            (string) getenv('TEST_PGUSERNAME'), (string) getenv('TEST_PGPASSWORD')))->catalog();
        (new \FlexChassis\Testing\TestResourceGuard($guard, $catalog))->assertOwnedDestructiveTarget($runtime->getDatabaseName());
        $admin = new \Illuminate\Database\PostgresConnection($catalog->pdo(), $runtime->getDatabaseName());
        $account = $binding->account_id; $actor = UuidV7::generate(); $company = UuidV7::generate(); $role = UuidV7::generate();
        $assignment = UuidV7::generate(); $session = UuidV7::generate(); $slug = 'notify_'.bin2hex(random_bytes(6));
        $label = 'c_'.str_replace('-', '', $company);
        $admin->transaction(function () use ($admin, $account, $actor, $company, $role, $assignment, $session, $slug, $label): void {
            $admin->table('org.companies')->insert(['id' => $company, 'name' => 'Synthetic recipient company', 'kind' => 'legal_entity', 'label' => $label, 'path' => $label]);
            $admin->table('org.users')->insert(['id' => $actor, 'full_name' => 'Synthetic recipient', 'email' => $actor.'@s06.test']);
            $admin->table('org.company_members')->insert(['company_id' => $company, 'user_id' => $actor]);
            $admin->table('access.roles')->insert(['account_id' => $account, 'id' => $role, 'company_id' => $company, 'code' => $slug, 'name' => $slug, 'scope_ceiling' => 'company']);
            $admin->table('access.user_role_assignments')->insert(['id' => $assignment, 'principal_type' => 'user', 'principal_id' => $actor, 'role_id' => $role, 'company_id' => $company]);
            $admin->table('access.role_permissions')->insert(['account_id' => $account, 'role_id' => $role, 'module_key' => 'notifications', 'entity_key' => 'inbox', 'action' => 'view', 'permission_key' => 'notifications.inbox.view', 'data_scope' => 'company', 'effect' => 'allow']);
            $admin->table('access.active_role_sessions')->insert([
                'account_id' => $account, 'id' => $session, 'session_id' => $session, 'active_assignment_id' => $assignment,
                'session_key' => hash('sha256', $session), 'channel' => 'web_session', 'principal_type' => 'user', 'principal_id' => $actor,
                'company_id' => $company, 'active_role_id' => $role, 'assignment_id' => $assignment, 'bound_role_revision' => 1, 'session_epoch' => 1,
            ]);
            $admin->table('org.entitlement_cache')->insertOrIgnore([
                'id' => 1, 'account_id' => $account, 'policy_epoch' => 1, 'base_plan_version' => 'synthetic@1', 'org_mode' => 'holding',
                'payload_json' => '{}', 'payload_jcs' => '{}', 'key_id' => 'f36-fixture', 'ed25519_sig' => str_repeat('0', 128),
                'issued_at' => $admin->raw('pg_catalog.clock_timestamp()'), 'expires_at' => $admin->raw("pg_catalog.clock_timestamp() + interval '10 minutes'"),
                'stale_until' => $admin->raw("pg_catalog.clock_timestamp() + interval '10 minutes'"),
            ]);
        });
        $epochs = $admin->selectOne(<<<'SQL'
            SELECT r.role_revision, f.access_epoch, f.org_scope_epoch, h.hierarchy_epoch, e.policy_epoch,
                s.session_epoch
            FROM access.roles r JOIN access.epoch_fence f ON f.company_id=r.company_id AND f.principal_type='user' AND f.principal_id=?
            JOIN org.tree_meta h ON h.id=1 JOIN org.entitlement_cache e ON e.id=1 AND e.account_id=r.account_id
            JOIN access.active_role_sessions s ON s.id=? WHERE r.id=?
            SQL, [$actor,$session,$role]);
        self::assertNotNull($epochs);
        $admin->table('access.active_role_sessions')->where('id', $session)->update(['bound_role_revision' => $epochs->role_revision]);
        $proof = ['role_id' => $role, 'role_slug' => $slug, 'session_id' => $session, 'assignment_id' => $assignment,
            'incarnation' => $binding->incarnation, 'recovery_generation' => $binding->recovery_generation] + (array) $epochs;
        $admin->table('notifications.ntf_recipient_authorities')->insert(['account_id'=>$account,'company_id'=>$company,'user_id'=>$actor,'session_id'=>$session,'proof_ref'=>json_encode($proof, JSON_THROW_ON_ERROR)]);
        $scope = new ScopeContext('flexcrm',$account,$binding->incarnation,$company,ScopeMode::Scoped,[$company],$actor,$role,SchemaSearchPath::from(['messenger','notifications','integration','ext']),scopeGucNoun:'company',binding:new TenantBindingExpectation($binding->resource_ref,$binding->incarnation,$binding->recovery_generation));
        $system = new ScopeContext('flexcrm',$account,$binding->incarnation,null,ScopeMode::System,[],null,null,SchemaSearchPath::from(['messenger','notifications','integration','ext']),scopeGucNoun:'company',binding:$scope->binding);
        $this->app->instance(\FlexCrm\Modules\Notifications\Application\Services\NotificationDeliveryPolicy::class, new \FlexCrm\Modules\Notifications\Application\Services\NotificationDeliveryPolicy(true));
        $store = $this->app->make(Notifications::class);
        $store->saveMatrix($scope, [['category'=>'files','channel'=>'email','mode'=>'instant']], PgNotifications::matrixVersion($store->preferences($scope)), UuidV7::generate(), str_repeat('c',64));
        $node=UuidV7::generate();
        $stage = function (bool $realtime = false, ?ScopeContext $context = null, ?string $targetNode = null) use ($runtime,$scope,$store,$actor,$node): string {
            $context ??= $scope;
            $targetNode ??= $node;
            $source = UuidV7::generate();
            TenantSqlTransaction::run($runtime,$context,fn () => $store->stage($context->scopeId,new NotificationInput($source,$actor,'files','ambient_digest',null,json_encode(['source'=>'files','node_id'=>$targetNode,'title'=>'closed-title','preview'=>'closed-preview'],JSON_THROW_ON_ERROR)),$realtime));

            return $source;
        };
        $stage();
        $config=$runtime->getConfig(); unset($config['name'],$config['url']);
        $config=array_replace($config,['username'=>'messenger_worker','password'=>getenv('FLEXCRM_DB_PASSWORD_COMMS_SOCIAL_WORKER')]);
        $container=new \Illuminate\Container\Container();
        $container->instance('config',new \Illuminate\Config\Repository(['database'=>['connections'=>['pgsql'=>$config]]]));
        $manager=new \Illuminate\Database\DatabaseManager($container,new \Illuminate\Database\Connectors\ConnectionFactory($container));
        $hygiene=new \FlexChassis\Runtime\ConnectionHygiene($manager);
        $workerRuntime=new \FlexChassis\Runtime\SafeTenantRuntime($hygiene,$this->app->make(\FlexChassis\Runtime\TenantSqlGuard::class));
        $policy=new \FlexCrm\Modules\Notifications\Application\Services\NotificationDeliveryPolicy(true);
        $workerStore=new PgNotifications($manager,$workerRuntime,new \FlexCrm\Modules\Messenger\Infrastructure\Repositories\PgMessengerTransaction($manager,$workerRuntime),$this->app->make(\FlexCrm\Modules\Notifications\Infrastructure\Repositories\ReadActionInboxRepository::class),$policy,$this->app);
        $owner=new class($manager) implements \FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityAclAuthority {
            public int $calls=0; public bool $revoking=true; public ?\Closure $afterCheck = null;
            public function __construct(private \Illuminate\Database\DatabaseManager $manager) {}
            public function evaluate(\FlexCrm\Modules\Messenger\Domain\MessengerAccess $access,\FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference $entity,bool $provisioning): \FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityAccessDecision { return new \FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityAccessDecision(!$this->revoking); }
            public function checkBatch(\FlexCrm\Modules\Messenger\Domain\MessengerAccess $access,array $entities): array {
                if ($this->manager->connection('pgsql')->transactionLevel() !== 0) throw new \RuntimeException('Owner check in transaction');
                $this->calls++;
                if ($this->afterCheck !== null) { ($this->afterCheck)(); }

                return array_fill_keys(array_map(static fn ($entity): string => $entity->key(), $entities), !$this->revoking || $this->calls === 1);
            }
        };
        $mailer=new class implements \FlexCrm\Modules\Notifications\Contracts\DigestMailer {
            public array $attempts=[]; public array $lookups=[]; public string $statusState = 'delivered';
            public function deliver(string $account,string $recipient,array $items,string $operationId): string { $this->attempts[$operationId]=$items; throw new \RuntimeException('lost reply'); }
            public function status(string $account,string $recipient,string $operationId): string { $this->lookups[]=$operationId; return $this->statusState; }
        };
        $pipeline=new \FlexCrm\Modules\Notifications\Application\Services\DigestDeliveryPipeline($manager,$workerStore,$mailer,$hygiene,$workerRuntime,new \FlexCrm\Modules\Notifications\Infrastructure\NotificationProcessScope(),$owner,$policy,$this->app->make(\FlexChassis\Kernel\Database\StateMachineSqlGuard::class));
        $denied=$pipeline->run($system);
        self::assertSame('suppressed_empty',$denied['state']); self::assertSame([],$mailer->attempts);
        $owner->revoking = false;
        $firstDigest = $stage();
        $secondDigest = $stage(targetNode: UuidV7::generate());
        $lost = $pipeline->run($system);
        self::assertSame('uncertain', $lost['state']);
        self::assertArrayHasKey($lost['operationId'], $mailer->attempts);
        self::assertCount(2, $mailer->attempts[$lost['operationId']]);
        self::assertEqualsCanonicalizing([$firstDigest, $secondDigest], array_column($mailer->attempts[$lost['operationId']], 'latest_source_event_id'));
        self::assertStringNotContainsString('closed-title', json_encode($mailer->attempts, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('closed-preview', json_encode($mailer->attempts, JSON_THROW_ON_ERROR));
        $group = $admin->table('notifications.ntf_email_intents')->where('operation_id', $lost['operationId']);
        self::assertCount(2, (clone $group)->get());
        self::assertSame(1, (clone $group)->distinct()->count('window_key'));
        $store->saveMatrix($scope, [['category' => 'files', 'channel' => 'email', 'mode' => 'instant',
            'quiet_hours_json' => ['timezone' => 'Asia/Kathmandu', 'start_minute' => 0, 'end_minute' => 0]]],
            PgNotifications::matrixVersion($store->preferences($scope)), UuidV7::generate(), str_repeat('a', 64));
        (clone $group)->update(['retry_at' => $admin->raw("pg_catalog.clock_timestamp() - interval '1 minute'")]);
        $settled = $pipeline->run($system);
        self::assertSame('delivered', $settled['state']);
        self::assertSame($lost['operationId'], $settled['operationId']);
        self::assertSame(2, $settled['emailed']);
        self::assertSame([$lost['operationId']], $mailer->lookups);
        self::assertCount(1, $mailer->attempts);
        foreach ([['operation_id' => UuidV7::generate()], ['operation_id' => null], ['window_key' => 'changed']] as $invalid) {
            try {
                $admin->transaction(fn () => (clone $group)->update($invalid));
                self::fail('A frozen digest binding must be immutable.');
            } catch (\Illuminate\Database\QueryException $failure) {
                self::assertSame('23514', $failure->errorInfo[0]);
            }
        }

        // A muted page cannot starve the next eligible notice, nor can a recipient without proof.
        $mutedNode = UuidV7::generate();
        $store->savePreference($scope, 'sub_'.substr(hash('sha256', 'document:'.$mutedNode), 0, 32), 'off', null);
        $insertNotice = static function (string $id, string $source, string $companyId, string $target) use ($account, $actor): array {
            return ['id' => $id, 'account_id' => $account, 'company_id' => $companyId, 'source_event_id' => $source,
                'latest_source_event_id' => $source, 'coalesced_source_event_ids' => '{'.$source.'}', 'recipient_id' => $actor,
                'category' => 'files', 'urgency' => 'ambient_digest', 'is_mandatory_immediate' => false,
                'coalescing_key' => null, 'payload_json' => json_encode(['source' => 'files', 'node_id' => $target], JSON_THROW_ON_ERROR)];
        };
        $ids = array_map(static fn (): string => UuidV7::generate(), range(0, 502));
        sort($ids, SORT_STRING);
        $rows = [];
        for ($i = 0; $i < 501; $i++) {
            $rows[] = $insertNotice($ids[$i], UuidV7::generate(), $company, $mutedNode);
        }
        $withoutProof = UuidV7::generate();
        $ready = UuidV7::generate();
        $rows[] = $insertNotice($ids[501], $withoutProof, UuidV7::generate(), UuidV7::generate());
        $rows[] = $insertNotice($ids[502], $ready, $company, UuidV7::generate());
        foreach (array_chunk($rows, 100) as $chunk) {
            $admin->table('notifications.ntf_notifications')->insert($chunk);
        }
        self::assertSame('empty', $pipeline->run($system)['state']);
        self::assertSame('deferred', $pipeline->run($system)['state']);
        $admin->table('notifications.ntf_email_intents')->where('source_id', $withoutProof)
            ->update(['retry_at' => $admin->raw("pg_catalog.clock_timestamp() - interval '1 minute'")]);
        $next = $pipeline->run($system);
        self::assertSame('uncertain', $next['state']);
        self::assertCount(2, $mailer->attempts);
        self::assertSame([$ready], array_column($mailer->attempts[$next['operationId']], 'latest_source_event_id'));
        $admin->table('notifications.ntf_email_intents')->where('operation_id', $next['operationId'])
            ->update(['retry_at' => $admin->raw("pg_catalog.clock_timestamp() - interval '1 minute'")]);
        $mailer->statusState = 'uncertain';
        $fresh = $stage(targetNode: UuidV7::generate());
        $freshResult = $pipeline->run($system);
        self::assertSame('uncertain', $freshResult['state']);
        self::assertNotSame($next['operationId'], $freshResult['operationId']);
        self::assertSame([$fresh], array_column($mailer->attempts[$freshResult['operationId']], 'latest_source_event_id'));
        self::assertCount(3, $mailer->attempts);
        $mailer->statusState = 'delivered';
        $admin->table('notifications.ntf_email_intents')->whereIn('operation_id', [$next['operationId'], $freshResult['operationId']])
            ->update(['retry_at' => $admin->raw("pg_catalog.clock_timestamp() - interval '1 minute'")]);
        self::assertSame('delivered', $pipeline->run($system)['state']);
        self::assertSame('delivered', $pipeline->run($system)['state']);
        self::assertCount(3, $mailer->attempts);

        // The last owner call may race with lease expiry. No external send follows a lost fence.
        $leaseSource = $stage(targetNode: UuidV7::generate());
        $lastCall = $owner->calls + 2;
        $owner->afterCheck = function () use ($admin, $leaseSource, $lastCall, $owner): void {
            if ($owner->calls === $lastCall) {
                $admin->table('notifications.ntf_email_intents')->where('source_id', $leaseSource)
                    ->update(['lease_expires_at' => $admin->raw("pg_catalog.clock_timestamp() - interval '1 second'")]);
                $owner->afterCheck = null;
            }
        };
        self::assertSame('deferred', $pipeline->run($system)['state']);
        self::assertCount(3, $mailer->attempts);
        $owner->afterCheck = null;

        $intents = new \FlexCrm\Modules\Notifications\Infrastructure\Repositories\PgRealtimeIntents($manager, $workerRuntime,
            new \FlexCrm\Modules\Notifications\Infrastructure\Repositories\PgChannelVersions($manager),
            scopes: new \FlexCrm\Modules\Notifications\Infrastructure\NotificationProcessScope(), authority: $owner, policy: $policy);
        $publisher = new class($manager) implements \FlexCrm\Modules\Notifications\Contracts\RealtimeBroker {
            public array $messages = [];
            public function __construct(private \Illuminate\Database\DatabaseManager $manager) {}
            public function publish(array $channels, string $event, array $metadata): void {
                self::assertIdle($this->manager);
                $this->messages[] = compact('channels', 'event', 'metadata');
            }
            public function terminate(string $userKey): void { throw new \LogicException('Unexpected termination.'); }
            private static function assertIdle($manager): void {
                if ($manager->connection('pgsql')->transactionLevel() !== 0 || $manager->connection('pgsql')->getPdo()->inTransaction()) {
                    throw new \LogicException('Transport ran inside a worker transaction.');
                }
            }
        };
        $names = $this->createStub(\FlexCrm\Modules\Notifications\Contracts\RealtimeChannelNames::class);
        $names->method('accountChannel')->willReturn('notification-fixture');
        $worker = new \FlexCrm\Modules\Notifications\Application\Services\RealtimeIntentWorker($intents,
            $this->createStub(\FlexCrm\Modules\Notifications\Application\Ports\RealtimeSessions::class), $names, $publisher);
        $row = fn (string $source) => $admin->table('notifications.realtime_delivery_intents')->where('source_event_id', $source)->first();
        $makeDue = function (string $source) use ($admin): void {
            // Make only this synthetic intent earlier than unrelated fixture rows.
            $admin->table('notifications.realtime_delivery_intents')->where('source_event_id', $source)->update([
                'available_at' => $admin->raw("pg_catalog.clock_timestamp() - interval '1 minute'"),
                'expires_at' => $admin->raw("pg_catalog.clock_timestamp() + interval '5 minutes'"),
            ]);
        };

        $revoked = $stage(true);
        $makeDue($revoked);
        $owner->revoking = true;
        $owner->calls = 0;
        self::assertTrue($worker->process($system, notifications: true));
        self::assertSame('revoked', $row($revoked)->state);
        self::assertSame([], $publisher->messages);

        $owner->revoking = false;
        $admin->table('notifications.ntf_recipient_authorities')->where(['account_id' => $account, 'company_id' => $company, 'user_id' => $actor, 'session_id' => $session])->delete();
        $waiting = $stage(true);
        $makeDue($waiting);
        self::assertTrue($worker->process($system, notifications: true));
        $deferred = $row($waiting);
        self::assertSame('pending', $deferred->state);
        self::assertGreaterThan(time(), strtotime($deferred->available_at));
        self::assertSame([], $publisher->messages);
        $admin->table('notifications.ntf_recipient_authorities')->insert(['account_id'=>$account,'company_id'=>$company,'user_id'=>$actor,'session_id'=>$session,'proof_ref'=>json_encode($proof, JSON_THROW_ON_ERROR)]);
        // A zone switch and a changed digest mode keep the existing intent and source identity.
        $store->saveMatrix($scope, [['category' => 'files', 'channel' => 'in_app', 'mode' => 'daily',
            'quiet_hours_json' => ['timezone' => 'Asia/Kathmandu', 'start_minute' => 0, 'end_minute' => 0]]],
            PgNotifications::matrixVersion($store->preferences($scope)), UuidV7::generate(), str_repeat('d', 64));
        $makeDue($waiting);
        self::assertTrue($worker->process($system, notifications: true));
        self::assertSame('pending', $row($waiting)->state);
        self::assertSame($deferred->id, $row($waiting)->id);
        $store->saveMatrix($scope, [['category' => 'files', 'channel' => 'in_app', 'mode' => 'instant', 'quiet_hours_json' => null]],
            PgNotifications::matrixVersion($store->preferences($scope)), UuidV7::generate(), str_repeat('e', 64));
        $makeDue($waiting);
        self::assertTrue($worker->process($system, notifications: true));
        self::assertSame('completed', $row($waiting)->state);
        self::assertSame($deferred->id, $row($waiting)->id);
        self::assertSame([['channels' => ['private-notification-fixture'], 'event' => 'ntf.created', 'metadata' => ['source_event_id' => $waiting]]], $publisher->messages);

        $otherCompany = UuidV7::generate();
        $otherScope = new ScopeContext('flexcrm', $account, $binding->incarnation, $otherCompany, ScopeMode::Scoped, [$otherCompany], $actor, $role,
            SchemaSearchPath::from(['messenger', 'notifications', 'integration', 'ext']), scopeGucNoun: 'company', binding: $scope->binding);
        $isolated = $stage(true, $otherScope);
        $makeDue($isolated);
        self::assertTrue($worker->process($system, notifications: true));
        self::assertSame('pending', $row($isolated)->state);
        self::assertCount(1, $publisher->messages);

        $stale = $stage(true);
        $makeDue($stale);
        $replacement = UuidV7::generate();
        $owner->afterCheck = function () use ($admin, $stale, $replacement, $owner): void {
            $admin->table('notifications.realtime_delivery_intents')->where('source_event_id', $stale)->update(['lease_token' => $replacement]);
            $owner->afterCheck = null;
        };
        self::assertFalse($worker->process($system, notifications: true));
        self::assertSame('submitting', $row($stale)->state);
        self::assertSame($replacement, $row($stale)->lease_token);
        self::assertCount(1, $publisher->messages);

        $store->saveMatrix($scope, [['category' => 'approval', 'channel' => 'in_app', 'mode' => 'off']],
            PgNotifications::matrixVersion($store->preferences($scope)), UuidV7::generate(), str_repeat('1', 64));
        $mandatory = UuidV7::generate();
        TenantSqlTransaction::run($runtime, $scope, function () use ($store, $company, $actor, $mandatory): void {
            self::assertTrue($store->stage($company, new NotificationInput($mandatory, $actor, 'approval', 'mandatory_immediate', null, '{}'), true));
        });
        $makeDue($mandatory);
        self::assertTrue($worker->process($system, notifications: true));
        self::assertSame('completed', $row($mandatory)->state);
        self::assertSame(['source_event_id' => $mandatory], $publisher->messages[1]['metadata']);
        self::assertCount(2, $publisher->messages);

        $store->saveMatrix($scope, [['category' => 'files', 'channel' => 'in_app', 'mode' => 'hourly',
            'quiet_hours_json' => ['timezone' => 'Asia/Kathmandu', 'start_minute' => 0, 'end_minute' => 0]]],
            PgNotifications::matrixVersion($store->preferences($scope)), UuidV7::generate(), str_repeat('f', 64));
        $single = UuidV7::generate();
        $payload = json_encode(['source' => 'files', 'node_id' => $node], JSON_THROW_ON_ERROR);
        TenantSqlTransaction::run($runtime, $scope, function () use ($runtime, $single, $actor, $company, $payload): void {
            self::assertTrue($runtime->scalar('SELECT notifications.dispatch_notification_v1(?, ?, ?, ?, ?, NULL, ?::jsonb, true)',
                [$single, $actor, $company, 'files', 'ambient_digest', $payload], false));
        });
        $batch = $stage(true);
        foreach ([$single, $batch] as $source) {
            $notice = $admin->table('notifications.notifications')->where('latest_source_event_id', $source)->first();
            $expected = $policy->localWindowEnd(new \DateTimeImmutable($notice->updated_at), 'hourly', 'Asia/Kathmandu');
            self::assertSame($expected->getTimestamp(), (new \DateTimeImmutable($row($source)->available_at))->getTimestamp());
        }

        foreach ([
            ['hourly', 'America/New_York', '2026-03-08T01:30:00-05:00', '2026-03-08T07:00:00+00:00', 0, 0],
            ['hourly', 'America/New_York', '2026-11-01T01:30:00-04:00', '2026-11-01T07:00:00+00:00', 0, 0],
            ['daily', 'Asia/Kathmandu', '2026-12-17T17:00:00+05:45', '2026-12-17T18:15:00+00:00', 0, 0],
            ['hourly', 'Europe/Astrakhan', '2026-12-17T21:50:00+04:00', '2026-12-18T03:00:00+00:00', 1320, 420],
        ] as [$mode, $timezone, $at, $expected, $start, $end]) {
            $quiet = ['timezone' => $timezone, 'start_minute' => $start, 'end_minute' => $end];
            $preference = (object) ['digest_mode' => $mode, 'quiet_hours_json' => $quiet];
            $decision = $policy->decide('files', 'in_app', new \DateTimeImmutable($at), $preference, true);
            self::assertSame($expected, (new \DateTimeImmutable($decision['nextAt']))->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM));
            $sqlDue = $admin->scalar('SELECT notifications.delivery_due_v2(?, ?::jsonb, ?::timestamptz, ?::timestamptz)', [$mode, json_encode($quiet, JSON_THROW_ON_ERROR), $at, $at]);
            self::assertSame($expected, (new \DateTimeImmutable($sqlDue))->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM));
        }
    }

}
