<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Messenger;

use DateTimeImmutable;
use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\{SchemaSearchPath, ScopeContext, ScopeMode, TenantBindingExpectation};
use FlexChassis\Testing\ServiceComponentTestCase;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Notifications\Application\Actions\{PreviewDeliveryPolicyAction, SendNotificationTestAction, UpdateNotificationPreferenceAction};
use FlexCrm\Modules\Notifications\Application\Dtos\PreviewDeliveryPolicyInput;
use FlexCrm\Modules\Notifications\Application\Ports\Notifications;
use FlexCrm\Modules\Notifications\Application\Queries\ReadNotificationTestStatusQuery;
use FlexCrm\Modules\Notifications\Application\Services\NotificationDeliveryPolicy;
use FlexCrm\Modules\Notifications\Infrastructure\Repositories\PgNotifications;
use FlexCrm\Modules\Notifications\Infrastructure\Repositories\PreviewDeliveryPolicyRepository;
use FlexCrm\Modules\Notifications\Infrastructure\NotificationProcessScope;

final class PreviewDeliveryPolicyTest extends ServiceComponentTestCase
{
    public function testAccountMatrixConflictReplayAndCompanyScopedSyntheticReceipt(): void
    {
        $binding = $this->runtimeConnection()->selectOne('SELECT * FROM public.tenant_binding WHERE singleton');
        $actor = UuidV7::generate(); $role = UuidV7::generate();
        $primary = $this->access($binding, $actor, $role, UuidV7::generate());
        $secondary = $this->access($binding, $actor, $role, UuidV7::generate());
        $store = $this->app->make(Notifications::class);
        $action = $this->app->make(UpdateNotificationPreferenceAction::class);
        $old = PgNotifications::matrixVersion($store->preferences($primary->scope));
        $entity = UuidV7::generate();
        $muteKey = 'sub_'.substr(hash('sha256', 'task:'.$entity), 0, 32);
        $private = ['state' => 'subscribed_muted', 'entity_type' => 'task', 'entity_id' => $entity];
        $store->savePreference($primary->scope, $muteKey, 'off', $private);
        self::assertSame($old, PgNotifications::matrixVersion($store->preferences($primary->scope)));
        self::assertSame([], $store->preferences($secondary->scope));
        self::assertSame('subscribed_muted', $store->entitySubscription($primary->scope, 'task', $entity)?->state);
        self::assertNull($store->entitySubscription($secondary->scope, 'task', $entity));
        $inputs = $this->app->make(PreviewDeliveryPolicyRepository::class);
        self::assertTrue($inputs->policyInputs($primary, 'tasks', ['kind' => 'task', 'id' => $entity])['muted']);
        self::assertFalse($inputs->policyInputs($secondary, 'tasks', ['kind' => 'task', 'id' => $entity])['muted']);
        foreach ([
            fn () => $action->handle($primary->scope, $muteKey, 'instant', null),
            fn () => $action->matrix($primary->scope, [['category' => $muteKey, 'channel' => 'in_app', 'mode' => 'instant']], $old, UuidV7::generate(), str_repeat('a', 64)),
            fn () => new PreviewDeliveryPolicyInput('in_app', $muteKey, 'UTC', '2026-12-17T23:00:00Z'),
        ] as $reserved) {
            try {
                $reserved();
                self::fail('A public setting accessed an internal subscription.');
            } catch (\InvalidArgumentException) {
                self::assertSame('subscribed_muted', $store->entitySubscription($primary->scope, 'task', $entity)?->state);
            }
        }
        $quiet = ['timezone' => 'Europe/Astrakhan', 'start_minute' => 1320, 'end_minute' => 420];
        $changes = [['category' => 'tasks', 'channel' => 'in_app', 'mode' => 'instant', 'quiet_hours_json' => $quiet]];
        $key = UuidV7::generate(); $hash = hash('sha256', json_encode($changes, JSON_THROW_ON_ERROR));
        $written = $action->matrix($primary->scope, $changes, $old, $key, $hash);
        self::assertSame('instant', $written[0]->channel_modes->in_app);
        self::assertEquals($written, $store->preferences($secondary->scope));
        self::assertEquals($written, $action->matrix($primary->scope, $changes, $old, $key, $hash));
        self::assertStringNotContainsString($entity, json_encode($written, JSON_THROW_ON_ERROR));
        // Construct a pre-existing receipt from the original implementation containing an internal row.
        $legacy = UuidV7::generate();
        $runtime = $this->runtimeConnection();
        TenantSqlTransaction::run($runtime, $primary->scope, function () use ($runtime, $primary, $legacy, $hash, $written, $muteKey, $private): void {
            $runtime->table('notifications.ntf_preference_commands')->insert([
                'account_id' => $primary->scope->accountId, 'user_id' => $primary->scope->actorId,
                'company_id' => $primary->scope->scopeId, 'role_id' => $primary->scope->activeRoleId,
                'request_key' => $legacy, 'input_hash' => $hash,
                'response_items' => json_encode([...$written, ['category' => $muteKey, 'digest_mode' => 'off', 'channel_modes' => [], 'quiet_hours_json' => $private]], JSON_THROW_ON_ERROR),
            ]);
        });
        $replay = $action->matrix($primary->scope, $changes, $old, $legacy, $hash);
        self::assertEquals($written, $replay);
        self::assertSame(PgNotifications::matrixVersion($written), PgNotifications::matrixVersion($replay));
        self::assertStringNotContainsString($entity, json_encode($replay, JSON_THROW_ON_ERROR));
        self::assertSame('subscribed_muted', $store->entitySubscription($primary->scope, 'task', $entity)?->state);
        try {
            $action->matrix($secondary->scope, $changes, $old, UuidV7::generate(), $hash);
            self::fail('Stale concurrent matrix accepted');
        } catch (DomainProblem $problem) { self::assertSame(409, $problem->httpStatus()); }
        $preview = $this->app->make(PreviewDeliveryPolicyAction::class);
        $decision = $preview->handle($secondary, new PreviewDeliveryPolicyInput('in_app', 'tasks', 'Europe/Astrakhan', '2026-12-17T23:00:00+04:00'));
        self::assertSame('quiet_hours', $decision['reason']);
        self::assertSame('2026-12-18T07:00:00+04:00', $decision['nextAt']);
        self::assertSame('mandatory', $preview->handle($secondary, new PreviewDeliveryPolicyInput('in_app', 'security', 'UTC', '2026-12-17T23:00:00Z'))['reason']);
        self::assertSame('channel_unavailable', $preview->handle($secondary, new PreviewDeliveryPolicyInput('sms', 'tasks', 'UTC', '2026-12-17T23:00:00Z'))['reason']);
        $send = $this->app->make(SendNotificationTestAction::class); $read = $this->app->make(ReadNotificationTestStatusQuery::class);
        $input = ['category' => 'tasks', 'channel' => 'in_app', 'fixtureId' => 'test-notice'];
        $key = UuidV7::generate(); $hash = hash('sha256', json_encode($input, JSON_THROW_ON_ERROR));
        $operation = $send->handle($primary, $input, $key, $hash);
        self::assertSame($operation, $send->handle($primary, $input, $key, $hash));
        self::assertSame(['state' => 'delivered'], $read->handle($primary, $operation['operationId']));
        self::assertNull($read->handle($secondary, $operation['operationId']));
    }

    public function testRecipientDiscoverySkipsHistoricalDenialsButDefersAmbiguousAndLockedOwner(): void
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
        $assignment = UuidV7::generate(); $slug = 'notify_'.bin2hex(random_bytes(6));
        $label = 'c_'.str_replace('-', '', $company);
        $admin->transaction(function () use ($admin, $account, $actor, $company, $role, $assignment, $slug, $label): void {
            $admin->table('org.companies')->insert(['id' => $company, 'name' => 'Recipient sessions', 'kind' => 'legal_entity', 'label' => $label, 'path' => $label]);
            $admin->table('org.users')->insert(['id' => $actor, 'full_name' => 'Recipient', 'email' => $actor.'@s06.test']);
            $admin->table('org.company_members')->insert(['company_id' => $company, 'user_id' => $actor]);
            $admin->table('access.roles')->insert(['account_id' => $account, 'id' => $role, 'company_id' => $company, 'code' => $slug, 'name' => $slug, 'scope_ceiling' => 'company']);
            $admin->table('access.user_role_assignments')->insert(['id' => $assignment, 'principal_type' => 'user', 'principal_id' => $actor, 'role_id' => $role, 'company_id' => $company]);
            $admin->table('access.role_permissions')->insert(['account_id' => $account, 'role_id' => $role, 'module_key' => 'notifications', 'entity_key' => 'inbox', 'action' => 'view', 'permission_key' => 'notifications.inbox.view', 'data_scope' => 'company', 'effect' => 'allow']);
            $admin->table('org.entitlement_cache')->insertOrIgnore([
                'id' => 1, 'account_id' => $account, 'policy_epoch' => 1, 'base_plan_version' => 'synthetic@1', 'org_mode' => 'holding',
                'payload_json' => '{}', 'payload_jcs' => '{}', 'key_id' => 'f36-fixture', 'ed25519_sig' => str_repeat('0', 128),
                'issued_at' => $admin->raw('pg_catalog.clock_timestamp()'), 'expires_at' => $admin->raw("pg_catalog.clock_timestamp() + interval '10 minutes'"),
                'stale_until' => $admin->raw("pg_catalog.clock_timestamp() + interval '10 minutes'"),
            ]);
        });
        $epochs = $admin->selectOne(<<<'SQL'
            SELECT r.role_revision, f.access_epoch, f.org_scope_epoch, h.hierarchy_epoch, e.policy_epoch
            FROM access.roles r JOIN access.epoch_fence f ON f.company_id=r.company_id AND f.principal_type='user' AND f.principal_id=?
            JOIN org.tree_meta h ON h.id=1 JOIN org.entitlement_cache e ON e.id=1 AND e.account_id=r.account_id WHERE r.id=?
            SQL, [$actor,$role]);
        self::assertNotNull($epochs);
        $newSession = function (bool $valid) use ($admin, $account, $actor, $company, $role, $assignment, $slug, $binding, $epochs): string {
            $session = UuidV7::generate();
            $admin->table('access.active_role_sessions')->insert([
                'account_id' => $account, 'id' => $session, 'session_id' => $session, 'active_assignment_id' => $assignment,
                'session_key' => hash('sha256', $session), 'channel' => 'web_session', 'principal_type' => 'user', 'principal_id' => $actor,
                'company_id' => $company, 'active_role_id' => $role, 'assignment_id' => $assignment,
                'bound_role_revision' => $epochs->role_revision, 'session_epoch' => 1, 'invalidated_at' => $valid ? null : now(),
            ]);
            $proof = ['role_id' => $role, 'role_slug' => $slug, 'session_id' => $session, 'assignment_id' => $assignment,
                'incarnation' => $binding->incarnation, 'recovery_generation' => $binding->recovery_generation, 'session_epoch' => 1] + (array) $epochs;
            $admin->table('notifications.ntf_recipient_authorities')->insert(['account_id' => $account, 'company_id' => $company,
                'user_id' => $actor, 'session_id' => $session, 'proof_ref' => json_encode($proof, JSON_THROW_ON_ERROR)]);

            return $session;
        };
        for ($i = 0; $i < 5; $i++) {
            $newSession(false);
        }
        $valid = $newSession(true);
        $config = array_replace($runtime->getConfig(), ['username' => 'messenger_worker', 'password' => getenv('FLEXCRM_DB_PASSWORD_COMMS_SOCIAL_WORKER')]);
        unset($config['name'], $config['url']);
        $container = new \Illuminate\Container\Container();
        $container->instance('config', new \Illuminate\Config\Repository(['database' => ['connections' => ['pgsql' => $config]]]));
        $manager = new \Illuminate\Database\DatabaseManager($container, new \Illuminate\Database\Connectors\ConnectionFactory($container));
        $hygiene = new \FlexChassis\Runtime\ConnectionHygiene($manager);
        $workerRuntime = new \FlexChassis\Runtime\SafeTenantRuntime($hygiene, new \FlexChassis\Runtime\TenantSqlGuard());
        $worker = new ScopeContext('flexcrm', $account, $binding->incarnation, null, ScopeMode::System, [], null, null,
            SchemaSearchPath::from(['messenger', 'notifications', 'integration', 'ext']), scopeGucNoun: 'company',
            binding: new TenantBindingExpectation($binding->resource_ref, $binding->incarnation, $binding->recovery_generation));
        $scope = new NotificationProcessScope();
        $read = fn () => $scope->verifiedRecipient($manager, $workerRuntime, $worker, $company, $actor);
        self::assertSame($valid, $read()?->scope->extensionGucs['messenger.recipient_session_id']);
        $alternate = $newSession(true);
        self::assertNull($read());
        $admin->beginTransaction();
        try {
            self::assertNotNull($admin->table('access.active_role_sessions')->where('id', $alternate)->lockForUpdate()->first());
            self::assertNull($read(), 'A busy valid reference must not be discarded in favour of another session.');
        } finally {
            $admin->rollBack();
        }
        $admin->table('access.active_role_sessions')->where('id', $alternate)->update(['invalidated_at' => now()]);
        self::assertSame($valid, $read()?->scope->extensionGucs['messenger.recipient_session_id']);
        $manager->disconnect('pgsql');
    }

    public function testUtcWindowAndRealQuietBoundaryAtDaylightSavingTransition(): void
    {
        $policy = new NotificationDeliveryPolicy(true);
        $quiet = (object) ['digest_mode' => 'instant', 'quiet_hours_json' => ['timezone' => 'America/New_York', 'start_minute' => 1320, 'end_minute' => 210]];
        $time = new DateTimeImmutable('2026-03-08T01:30:00-05:00');
        self::assertSame('2026-03-08T07:30:00+00:00', (new DateTimeImmutable($policy->decide('tasks', 'email', $time, $quiet, true)['nextAt']))->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM));
        self::assertSame($policy->windowEnd($time, 'daily')->getTimestamp(), $policy->windowEnd($time->setTimezone(new \DateTimeZone('Asia/Tokyo')), 'daily')->getTimestamp());
    }

    private function access(object $binding, string $actor, string $role, string $company): MessengerAccess
    {
        return new MessengerAccess(new ScopeContext('flexcrm', $binding->account_id, $binding->incarnation, $company, ScopeMode::Scoped, [$company], $actor, $role,
            SchemaSearchPath::from(['messenger', 'notifications', 'integration', 'ext']), scopeGucNoun: 'company', binding: new TenantBindingExpectation($binding->resource_ref, $binding->incarnation, $binding->recovery_generation)), false, ['notifications.preferences.manage']);
    }
}
