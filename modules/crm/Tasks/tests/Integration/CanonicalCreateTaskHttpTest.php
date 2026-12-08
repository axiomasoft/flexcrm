<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Tests\Integration;

use Composer\Autoload\ClassLoader;
use DateTimeImmutable;
use FlexChassis\Kernel\Database\TransactionState;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Testing\TestGuardConfig;
use FlexCrm\Modules\Access\Infrastructure\Cache\RedisEntitlementSeatCache;
use FlexCrm\Modules\Entitlements\Application\Services\Ed25519SnapshotSigner;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotPolicy;
use FlexCrm\Modules\Provisioning\Contracts\ProvisionAccountCommand;
use FlexCrm\Modules\Provisioning\Infrastructure\TenantInitialSeeder;
use FlexCrm\Tests\CrmCore\Feature\AccessControl\AccessHttpPostgresTestCase;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Redis\Events\CommandExecuted;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Data\Context\ExtensionRef;
use Tenant\Data\Context\Selection;
use Tenant\Data\Verification\BindingExpectation;

$root = dirname(__DIR__, 5);
$fixtures = new ClassLoader();
$fixtures->addPsr4('FlexCrm\\Modules\\Provisioning\\', $root.'/modules/central/Provisioning/src');
$fixtures->addPsr4('FlexCrm\\Modules\\Entitlements\\', $root.'/modules/central/Entitlements/src');
$fixtures->register();
require_once $root.'/apps/crm/tests/Feature/AccessControl/RoleAntiEscalationGuardTest.php';

abstract class CanonicalTaskHttpTestCase extends AccessHttpPostgresTestCase
{
    private bool $handlingTaskRequest = false;

    protected function migratedTemplate(): string
    {
        return 'flexcrm_test_'.TestGuardConfig::forPrefix('flexcrm')->runId().'_tpl_v1';
    }

    /** @return array<string, bool> */
    protected function taskFeatures(): array
    {
        return ['tasks.core.enabled' => true];
    }

    protected function entitlementPolicy(): SnapshotPolicy
    {
        return new SnapshotPolicy('active', 'none', 'holding', null, ['base:plan' => ['state' => 'active', 'plan_version' => 'smb_pro@1']],
            $this->taskFeatures(), []);
    }

    protected function selection(?ExtensionRef $scope = null, ?BindingExpectation $binding = null): Selection
    {
        return parent::selection($scope, $binding ?? new BindingExpectation($this->bindingMarker->resource_ref, $this->bindingMarker->incarnation, '1'));
    }

    protected function dispatch(Request $request, Selection $selection): Response
    {
        $request->attributes->set(Selection::class, $selection);
        $kernel = $this->app->make(Kernel::class);
        $this->handlingTaskRequest = true;
        try {
            $response = $kernel->handle($request);
            $kernel->terminate($request, $response);

            return $response;
        } finally {
            $this->handlingTaskRequest = false;
        }
    }

    protected function seed(): void
    {
        $resource = (object) (['database_name' => $this->database] + (array) $this->bindingMarker);
        $command = ProvisionAccountCommand::fromCanonical(json_encode([
            'operation_id' => UuidV7::generate(), 'signup_key' => 'tasks-http-fixture',
            'owner' => ['email' => 'owner@example.test', 'full_name' => 'Task Owner'],
            'account' => ['slug' => 'tasks-http', 'display_name' => 'Tasks', 'org_mode' => 'holding',
                'initial_companies' => [['name' => 'Task Company', 'kind' => 'holding_root', 'is_primary' => true]]],
            'entitlements' => ['base_plan_version' => 'smb_pro@1', 'funding_mode' => 'pre_billing_stub',
                'vertical_slots' => [], 'quota_overrides' => (object) []], 'scenario_preset' => null,
        ], JSON_THROW_ON_ERROR), static fn (array $input): string => hash('sha256', json_encode($input, JSON_THROW_ON_ERROR)));
        $maintenance = $this->pdo($this->database, 'crm_core_maintenance', self::liveValue('FLEXCRM_DB_PASSWORD_CRM_CORE_MAINTENANCE'));
        $this->activeCompany = (new TenantInitialSeeder())->seed($maintenance, $resource, $command, [
            'id' => self::ACTOR, 'primary_email' => 'owner@example.test', 'phone' => null,
            'full_name' => 'Task Owner', 'default_locale' => 'en', 'timezone' => 'UTC',
        ], $this->entitlementSnapshot->provisioningFields());

        $this->admin->transaction(function (): void {
            $this->bindFixtureScope($this->admin);
            $this->insertAccessRole(self::ROLE, 'auditor', []);
            $this->insertWebSession(self::ROLE, self::ACTOR);
        });
    }

    protected function setUp(): void
    {
        parent::setUp();
        $keys = sodium_crypto_sign_keypair();
        $kid = 'tasks-http-fixture';
        $this->app['config']->set('entitlements.ed25519_public_keys', [$kid => sodium_crypto_sign_publickey($keys)]);
        $signed = (new Ed25519SnapshotSigner())->signSnapshot(
            accountId: $this->accountId, incarnation: 1, snapshotRevision: 1, policyEpoch: 1, billingState: 'active',
            basePlan: ['slot_key' => 'plan:base', 'plan_code' => 'business', 'purchased_seats' => 1, 'grace_excess_seats' => 0, 'pool_epoch' => 1, 'grace_ends_at' => null],
            slots: [], features: $this->taskFeatures(), limits: [], keyId: $kid, secretKey: sodium_crypto_sign_secretkey($keys), issuedAt: new DateTimeImmutable(),
        );
        sodium_memzero($keys);
        $this->app->make(RedisEntitlementSeatCache::class)->putSignedSnapshot($this->accountId, $signed['jcs_json']);
        $this->app['events']->listen(QueryExecuted::class, function (QueryExecuted $query): void {
            if ($this->handlingTaskRequest) {
                self::assertSame('tenant', $query->connectionName, 'Kernel SQL must use the admitted tenant connection.');
                self::assertSame('crm_core_runtime', $query->connection->getConfig('username'));
            }
        });
        $this->app['redis']->connection($this->app['config']->get('cache.stores.tenant.connection'))
            ->setEventDispatcher($this->app['events']);
        $this->app['events']->listen(CommandExecuted::class, function (CommandExecuted $command): void {
            if ($this->handlingTaskRequest && ($command->parameters[0] ?? null) === RedisEntitlementSeatCache::snapshotKey($this->accountId)) {
                foreach ($this->app['db']->getConnections() as $connection) {
                    self::assertFalse(TransactionState::isOpen($connection), 'Signed entitlement lookups must run outside SQL transactions.');
                }
            }
        });
    }

    protected function taskGrant(string $permission, array $fieldPolicy = ['default_mode' => 'read_write']): void
    {
        [$module, $entity, $action] = explode('.', $permission);
        $this->admin->transaction(function () use ($permission, $fieldPolicy, $module, $entity, $action): void {
            $this->bindFixtureScope($this->admin);
            $policy = json_encode($fieldPolicy, JSON_THROW_ON_ERROR);
            $this->admin->table('access.role_permissions')->updateOrInsert([
                'account_id' => $this->accountId, 'role_id' => self::ROLE, 'permission_key' => $permission,
            ], [
                'company_id' => $this->activeCompany, 'module_key' => $module, 'entity_key' => $entity, 'action' => $action,
                'data_scope' => 'company', 'effect' => 'allow', 'field_policy_json' => $policy, 'fls_overrides' => $policy,
            ]);
        });
    }
}

#[Group('pg-integration')]
final class CanonicalCreateTaskHttpTest extends CanonicalTaskHttpTestCase
{
    public function test_create_and_replay_through_the_verified_crm_host(): void
    {
        $this->taskGrant('tasks.task.create');
        $writes = [];
        $this->app['events']->listen(QueryExecuted::class, static function (QueryExecuted $query) use (&$writes): void {
            if ($query->connectionName !== 'tenant'
                || !preg_match('/INSERT INTO tasks\.(?:tsk_)?tasks|integration\.store_operation_v1|"(?:integration)"\.(?:publish_event_v1|publish_ordered_event_v1)/i', $query->sql)) {
                return;
            }
            $writes[] = $query->connection->getPdo()->query(
                "SELECT session_user, current_user, pg_backend_pid(), pg_current_xact_id()::text, current_setting('flexcrm.account_id')"
            )->fetch(PDO::FETCH_NUM);
        });
        $request = ['title' => 'Canonical task', 'priority' => 3, 'estimatedSeconds' => 60];
        $key = ['Idempotency-Key' => str_repeat('r', 255)];
        $payload = self::json($this->accessRequest('POST', '/api/v1/tasks', $request, $key), 201);
        self::assertSame('Canonical task', $payload['title']);
        self::assertSame(60, $payload['estimatedSeconds']);
        self::assertSame('open', $payload['status']);
        self::assertCount(4, $writes, 'Task insert, both outbox publications, and the receipt must run in Tx1.');
        foreach ($writes as $writer) {
            self::assertSame($writes[0], $writer);
        }
        self::assertSame('crm_core_runtime', $writes[0][0]);
        self::assertSame('crm_core_runtime', $writes[0][1]);
        self::assertSame($this->accountId, $writes[0][4]);

        $replay = self::json($this->accessRequest('POST', '/api/v1/tasks', array_reverse($request, true), $key), 201);
        self::assertEquals($payload, $replay);
        self::assertCount(4, $writes);
        self::assertSame(1, $this->admin->table('tasks.tsk_tasks')->where('id', $payload['taskId'])->count());
        self::assertSame(2, $this->admin->table('integration.events')->where('payload_jcs', 'like', '%'.$payload['taskId'].'%')->count());
        self::assertSame(1, $this->admin->table('integration.idempotency_keys')->where('idempotency_key', $key['Idempotency-Key'])->count());
        self::json($this->accessRequest('POST', '/api/v1/tasks', ['title' => 'Different task'], $key), 409);
        self::assertCount(4, $writes);
    }

    public function test_field_policy_checks_nested_writes_and_projects_the_receipt_on_each_read(): void
    {
        $request = ['title' => 'Field policy task'];
        $key = ['Idempotency-Key' => 'field-projection'];
        self::json($this->accessRequest('POST', '/api/v1/tasks', $request, $key), 403);
        $this->taskGrant('tasks.task.create', ['default_mode' => 'read_write', 'fields' => [
            'custom_data.private' => ['mode' => 'read_only'],
        ]]);
        $denied = self::json($this->accessRequest('POST', '/api/v1/tasks', $request + ['customFieldsJson' => '{"private":"blocked"}'], $key), 403);
        self::assertSame('access.field_write_forbidden', $denied['error_code']);
        self::assertSame(0, $this->admin->table('tasks.tsk_tasks')->where('title', $request['title'])->count());

        $visible = self::json($this->accessRequest('POST', '/api/v1/tasks', $request, $key), 201);
        self::assertArrayHasKey('estimatedSeconds', $visible);
        $this->taskGrant('tasks.task.create', ['default_mode' => 'read_write', 'fields' => [
            'estimated_seconds' => ['mode' => 'hidden'],
        ]]);
        $projected = self::json($this->accessRequest('POST', '/api/v1/tasks', $request, $key), 201);
        self::assertSame($visible['taskId'], $projected['taskId']);
        self::assertArrayNotHasKey('estimatedSeconds', $projected);
        self::assertSame(1, $this->admin->table('tasks.tsk_tasks')->where('title', $request['title'])->count());
    }

    public function test_receipt_write_failure_rolls_back_the_task_and_both_publications(): void
    {
        $this->taskGrant('tasks.task.create');
        $request = ['title' => 'Receipt failure'];
        $key = ['Idempotency-Key' => 'rollback-receipt'];
        $this->admin->statement("ALTER TABLE integration.idempotency_keys ADD CONSTRAINT test_reject_receipt CHECK (idempotency_key <> 'rollback-receipt')");
        $publications = 0;
        $this->app['events']->listen(QueryExecuted::class, static function (QueryExecuted $query) use (&$publications): void {
            if ($query->connectionName === 'tenant' && preg_match('/"integration"\.publish_(?:ordered_)?event_v1/i', $query->sql)) {
                ++$publications;
            }
        });
        $eventsBefore = $this->admin->table('integration.events')->count();
        $response = $this->accessRequest('POST', '/api/v1/tasks', $request, $key);
        self::assertSame(500, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(2, $publications);
        self::assertSame(0, $this->admin->table('tasks.tsk_tasks')->where('title', $request['title'])->count());
        self::assertSame($eventsBefore, $this->admin->table('integration.events')->count());
        self::assertSame(0, $this->admin->table('integration.idempotency_keys')->where('idempotency_key', $key['Idempotency-Key'])->count());
        $this->admin->statement('ALTER TABLE integration.idempotency_keys DROP CONSTRAINT test_reject_receipt');
        $retried = self::json($this->accessRequest('POST', '/api/v1/tasks', $request, $key), 201);
        self::assertSame('Receipt failure', $retried['title']);
    }
}
