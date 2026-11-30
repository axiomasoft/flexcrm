<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\E2E\Security;

use AzGuard\AzGuard;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\TenantRef;
use App\Tenancy\OrgScopeFacility;
use FlexChassis\Outbox\Intent\UuidV7;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\QueueContextBoundary;
use FlexChassis\Runtime\QueueRegistry;
use FlexChassis\Runtime\Tenancy\QueueBoundaryFactory;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\AccessControl\Application\ActiveRoleSwitchService;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\AccessControl\Contracts\FieldPolicyEnforcerPort;
use FlexCrm\Modules\AccessControl\Infrastructure\AzGuard\Panels\CrmUserSubject;
use FlexCrm\Modules\AccessControl\Infrastructure\AzGuard\Panels\FlexCrmAccessPanelProvider;
use FlexCrm\Modules\AccessControl\Infrastructure\AzGuard\TenantDynamicConnectionResolver;
use FlexCrm\Modules\AccessControl\Infrastructure\Seeders\SystemRoleCatalogSeeder;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgAccessProof;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Redis\Events\CommandExecuted;
use Illuminate\Foundation\Application;
use Tenant\Contracts\Runtime\TenantRuntime;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/SixStageSecurityMatrixE2eTest.php';

#[Group('pg-integration')]
#[Group('e2e')]
final class AdminAccountantSwitchIsolationE2eTest extends SecurityHttpTestCase
{
    private const array FIELDS = ['salary', 'cost_price', 'margin', 'contact', 'contact.phone'];
    private const array RECORD = ['salary' => '150000', 'cost_price' => '500', 'margin' => '125',
        'contact' => ['phone' => '+79990001234']];

    public function test_five_role_round_trips_keep_rest_sql_fls_and_warm_permissions_isolated(): void
    {
        $this->startSecurity();
        [$accountant, $assignment, $source] = $this->prepareRoles();
        $expectedEpoch = $this->activeProof()->sessionEpoch;
        $firstHash = null;
        $clone = self::ROLES.'/'.$source.'/clone';
        $redisCacheReads = 0;
        $redis = $this->redis('cache');
        $redis->setEventDispatcher($this->app['events']);
        $this->app['events']->listen(CommandExecuted::class, static function (CommandExecuted $event) use (&$redisCacheReads): void {
            if (in_array(strtolower($event->command), ['eval', 'get'], true)
                && str_contains(json_encode($event->parameters, JSON_THROW_ON_ERROR), 'azguard:sets:v2:')) {
                ++$redisCacheReads;
            }
        });

        for ($round = 0; $round < 5; ++$round) {
            $admin = $this->activeProof();
            self::assertSame(self::ROLE, $admin->roleId);
            $created = self::json($this->requestAs($admin, 'POST', $clone, [
                'code' => 'matrix_clone_'.$round, 'name' => 'Matrix clone '.$round,
            ]), 201);
            self::assertIsString($created['role_id']);
            for ($warmup = 0; $warmup < 2; ++$warmup) {
                self::json($this->requestAs($admin, 'GET', self::ROLES), 200);
                self::assertSame(['new', 'won'], $this->visibleStages($admin));
            }

            $switched = $this->switchTo($accountant);
            $firstHash ??= $switched['ui_capabilities_hash'];
            self::assertSame($firstHash, $switched['ui_capabilities_hash']);
            $this->assertSwitch($switched, ++$expectedEpoch, $accountant, self::ROLE);
            $restricted = $this->activeProof();
            self::assertSame($accountant, $restricted->roleId);
            // Preserve the admitted role but send the previous tab's selection header.
            $this->accessProblem($this->requestAs($restricted, 'POST', $clone, ['code' => 'stale_tab', 'name' => 'Stale tab'],
                ['X-Active-Role-Id' => $admin->roleId]), 409, 'active_role_mismatch');
            $this->accessProblem($this->requestAs($restricted, 'POST', $clone, ['code' => 'never_created', 'name' => 'Denied']),
                403, 'authorization_denied');
            for ($warmup = 0; $warmup < 2; ++$warmup) {
                self::assertSame(['won'], $this->visibleStages($restricted));
                $this->assertFieldContours($restricted, 'accountant');
            }
            $restored = $this->switchTo(self::ROLE);
            $this->assertSwitch($restored, ++$expectedEpoch, self::ROLE, $accountant);
            self::assertNotSame($firstHash, $restored['ui_capabilities_hash']);
        }
        self::assertSame(self::ROLE, $this->session()->value('active_role_id'));
        self::assertSame(10, $this->switchEvents()->count());
        self::assertGreaterThan(0, $redisCacheReads, 'The permission-set cache must use live Redis.');
        self::assertFalse($this->admin->table('access.acc_roles')->whereIn('code', ['stale_tab', 'never_created'])->exists());

        $this->switchTo($accountant);
        $restricted = $this->activeProof();
        $this->admin->table('access.acc_user_role_assignments')->where('id', $assignment)->update(['revoked_at' => now()]);
        $this->accessProblem($this->requestAs($restricted, 'POST', $clone, ['code' => 'revoked_role', 'name' => 'Revoked role']),
            403, 'role_inactive');
    }

    public function test_failed_outbox_insert_rolls_back_the_role_switch_and_audit(): void
    {
        $this->startSecurity();
        [$accountant] = $this->prepareRoles();
        $before = $this->activeProof();
        $this->admin->statement("ALTER TABLE integration.events ADD CONSTRAINT p37_reject_switch_event
            CHECK (event_type <> 'access.active_role.switched')");

        $this->accessProblem($this->requestAs($before, 'POST', self::SWITCH, ['company_id' => self::COMPANY, 'role_id' => $accountant],
            ['X-Active-Role-Id' => $before->roleId]), 503, 'tenant_authority_unavailable');
        $after = $this->activeProof();
        self::assertSame($before->roleId, $after->roleId);
        self::assertSame($before->sessionEpoch, $after->sessionEpoch);
        self::assertSame($before->accessEpoch, $after->accessEpoch);
        self::assertSame(0, $this->switchEvents()->count());
        self::assertSame(0, $this->admin->table('access.azg_audit_log')->where('type', 'role.switched')->count());
    }

    public function test_department_head_uses_the_department_and_field_policy_from_the_catalog(): void
    {
        $this->startSecurity();
        $departmentHead = $this->addRole('department_head');
        $this->assign($departmentHead);
        $this->admin->table('org.org_department_members')->insert([
            'id' => UuidV7::generate(), 'company_id' => self::COMPANY, 'department_id' => $this->departments[0],
            'user_id' => self::ACTOR, 'role' => 'head',
        ]);
        $this->switchTo($departmentHead);
        $proof = $this->activeProof();
        self::assertSame(['new'], $this->visibleStages($proof));
        $this->assertFieldContours($proof, 'department_head');
    }

    public function test_a_signed_queue_frame_cannot_reuse_a_revoked_assignment(): void
    {
        $this->startSecurity();
        [$accountant, $assignment] = $this->prepareRoles();
        $this->switchTo($accountant);
        $proof = $this->activeProof();
        $this->admin->statement('GRANT CONNECT ON DATABASE "'.$this->database.'" TO crm_core_worker');
        $keys = sys_get_temp_dir().'/p37-job-'.bin2hex(random_bytes(16));
        self::assertTrue(mkdir($keys, 0700));
        $keyFile = $keys.'/queue-hmac.json';
        try {
            file_put_contents($keyFile, json_encode(['active' => 'p37', 'keys' => ['p37' => base64_encode(random_bytes(32))]], JSON_THROW_ON_ERROR), LOCK_EX);
            chmod($keyFile, 0600);
            $hygiene = new ConnectionHygiene($this->app['db']);
            $registry = new QueueRegistry(new FileSecrets($keys), $hygiene);
            $factory = new QueueBoundaryFactory($registry, $this->app->make(TenantRuntime::class),
                fn (): string => $this->app->make(OrgScopeFacility::ACTIVE)->recoveryGeneration);
            $admission = static fn (array $job): OrgAccessProof => new OrgAccessProof(
                self::ACCOUNT, self::COMPANY, self::ACTOR, $job['role_id'], 'spa', self::ACTOR,
                $job['access_epoch'], $proof->policyEpoch, $proof->orgEpoch, ['crm.deal.view'],
                sessionEpoch: $job['session_epoch'], roleRevision: $job['role_revision'], sessionKey: $job['session_key'],
            );
            $factory->register('p37.deal.read', fn (array $job) => $this->select($admission($job)),
                function (array $job) use ($admission): string {
                    $request = Request::create('/queue');
                    $request->attributes->set(OrgAccessProof::class, $admission($job));
                    $previous = $this->app->make('request');
                    $this->app->instance('request', $request);
                    try {
                        return $this->app->make(AccessPipelinePort::class)->prepare('crm.deal.view', ['stage'], collection: true)->activeRoleId;
                    } finally {
                        $this->app->instance('request', $previous);
                    }
                });
            $boundary = new QueueContextBoundary($registry, $hygiene);
            $envelope = $registry->seal('p37.deal.read', [
                'role_id' => $proof->roleId, 'role_revision' => $proof->roleRevision, 'access_epoch' => $proof->accessEpoch,
                'session_epoch' => $proof->sessionEpoch, 'session_key' => $proof->sessionKey, 'recovery_generation' => self::GENERATION,
            ]);
            self::assertSame($accountant, $boundary->run($envelope));
            $this->admin->table('access.acc_user_role_assignments')->where('id', $assignment)->update(['revoked_at' => now()]);
            $this->assertDenial(fn () => $boundary->run($envelope), 403, 'role_inactive');
        } finally {
            if (is_file($keyFile)) {
                unlink($keyFile);
            }
            rmdir($keys);
        }
    }

    protected function configureRuntime(Application $app): void
    {
        parent::configureRuntime($app);
        $app['config']->set('database.connections.tenant_queue.password', self::liveValue('FLEXCRM_DB_PASSWORD_CRM_CORE_WORKER'));
    }

    private function prepareRoles(): array
    {
        $this->admin->table('access.acc_roles')->where('id', self::ROLE)->update(['code' => 'company_admin']);
        $this->allowRoleAdministration();
        $this->copyCatalogGrant(self::ROLE, 'company_admin', 'crm.deal.view');
        $accountant = $this->addRole('accountant');
        $assignment = $this->assign($accountant);
        $source = UuidV7::generate();
        $this->insertAccessRole($source, 'matrix_template', []);
        $this->admin->table('access.acc_roles')->where('id', $source)->update(['scope_ceiling' => 'company']);

        return [$accountant, $assignment, $source];
    }

    private function addRole(string $code): string
    {
        $id = UuidV7::generate();
        $this->insertAccessRole($id, $code, []);
        foreach (['crm.deal.view', 'org.member.view'] as $permission) {
            $this->copyCatalogGrant($id, $code, $permission);
        }

        return $id;
    }

    private function copyCatalogGrant(string $role, string $code, string $permission): void
    {
        $grant = SystemRoleCatalogSeeder::catalog()[$code][$permission];
        $this->putGrant($role, $permission, [
            'data_scope' => $grant['scope']->value, 'field_policy' => $grant['fields'],
            'condition' => $grant['condition'] ?? [], 'stage_scope' => $grant['stages'] ?? [],
        ]);
    }

    /** @return list<string> */
    private function visibleStages(OrgAccessProof $proof): array
    {
        return $this->inRole($proof, function (): array {
            $db = $this->app->make(TenantDynamicConnectionResolver::class)->connection();
            $pipeline = $this->app->make(AccessPipelinePort::class);
            $prepared = $pipeline->prepare('crm.deal.view', ['stage'], collection: true);
            $panelProvider = new FlexCrmAccessPanelProvider($this->app);
            $query = $panelProvider->withReadSnapshot($db, 'crm.deal.view', null, false, null, function () use ($db) {
                $tenant = TenantRef::of('account', self::ACCOUNT);
                $panel = $this->app->make(AzGuard::class)->panel('crm')->inTenant($tenant);
                $subject = (new CrmUserSubject())->forceFill(['id' => self::ACTOR]);
                $subject->exists = true;
                $model = new class extends Model {
                    protected $connection = 'tenant';
                    protected $table = 'matrix_deals';
                };
                $fixtures = $db->query()->selectRaw('?::uuid company_id, ?::uuid department_id, ?::text stage',
                    [self::COMPANY, $this->departments[0], 'new'])
                    ->unionAll($db->query()->selectRaw('?::uuid, ?::uuid, ?::text', [self::COMPANY, $this->departments[1], 'won']))
                    ->unionAll($db->query()->selectRaw('?::uuid, ?::uuid, ?::text', [$this->foreignCompany, $this->departments[0], 'won']));
                return $panel->visibility()->visibleTo($panel->definition(), $model->newQuery()->fromSub($fixtures, 'matrix_deals'),
                    $subject, 'crm.deal.view', AccessScope::in($tenant));
            });

            return $pipeline->execute($prepared, static fn (): array => $query->orderBy('stage')->pluck('stage')->all());
        });
    }

    private function assertFieldContours(OrgAccessProof $proof, string $role): void
    {
        $queryField = $role === 'accountant' ? 'contact.phone' : 'cost_price';
        $this->inRole($proof, function () use ($role, $queryField): void {
            $pipeline = $this->app->make(AccessPipelinePort::class);
            $enforcer = $this->app->make(FieldPolicyEnforcerPort::class);
            $prepared = $pipeline->prepare('crm.deal.view', self::FIELDS, collection: true);
            $read = $enforcer->projectRead($prepared->fields, self::RECORD);
            $ai = $enforcer->redactForAi($prepared->fields, self::RECORD);
            if ($role === 'accountant') {
                self::assertSame('125', $read['margin']);
                self::assertSame('***1234', $read['contact']['phone']);
            } else {
                self::assertArrayNotHasKey('margin', $read);
                self::assertArrayNotHasKey('cost_price', $read);
                self::assertSame('+79990001234', $read['contact']['phone']);
            }
            foreach (['salary', 'cost_price', 'margin'] as $sensitive) {
                self::assertArrayNotHasKey($sensitive, $ai);
            }
            $this->assertDenial(fn () => $enforcer->assertWrite($prepared->fields, ['margin' => '900']),
                403, 'field_write_forbidden');

            foreach ([$queryField, 'nonexistent_field'] as $field) {
                $this->assertDenial(
                    fn () => $enforcer->assertQuery($prepared->fields, ['filter' => [$field => ['eq' => '900']]]),
                    400, 'invalid_query_field',
                );
            }
        });

        $search = '/api/v1/search?q=Mercury&types=user&field=';
        self::json($this->requestAs($proof, 'GET', $search.'display_name'), 200);
        $bodies = [];
        foreach ([$queryField, 'nonexistent_field'] as $field) {
            $response = $this->requestAs($proof, 'GET', $search.rawurlencode($field));
            $this->accessProblem($response, 400, 'invalid_query_field');
            self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
            $bodies[] = $response->getContent();
        }
        self::assertSame($bodies[0], $bodies[1]);
    }

    private function assertDenial(callable $work, int $status, string $code): WireError
    {
        try {
            $work();
        } catch (WireError $error) {
            self::assertSame([$status, $code], [$error->status, $error->errorCode]);

            return $error;
        }

        self::fail('The requested field crossed the policy boundary.');
    }

    private function assertSwitch(array $response, int $epoch, string $to, string $from): void
    {
        self::assertSame($epoch, $response['session_epoch']);
        self::assertSame($to, $response['active_role_id']);
        self::assertSame($to, $this->session()->value('active_role_id'));
        $event = $this->switchEvents()->whereRaw("(payload_jcs::jsonb->>'session_epoch')::bigint = ?", [$epoch])->sole();
        $payload = json_decode($event->payload_jcs, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($from, $payload['old_role_id']);
        self::assertSame($to, $payload['new_role_id']);
        self::assertSame(self::ACTOR, $payload['user_id']);
        self::assertSame($this->activeProof()->accessEpoch, $payload['access_epoch']);
        self::assertEqualsCanonicalizing(ActiveRoleSwitchService::CONSUMERS, $this->admin->table('integration.deliveries')
            ->where('event_id', $event->event_id)->pluck('consumer_name')->all());
    }

    private function switchEvents(): \Illuminate\Database\Query\Builder
    {
        return $this->admin->table('integration.events')->where('event_type', 'access.active_role.switched')
            ->where('stream_key', 'access:user:'.self::ACTOR);
    }
}
