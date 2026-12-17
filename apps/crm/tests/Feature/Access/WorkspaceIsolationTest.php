<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\Access;

use AzGuard\Authorization\Internal\EvaluationFrame;
use AzGuard\Authorization\Internal\Query\PredicateCompiler;
use AzGuard\AzGuard;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\CodeStateToken;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Identity\ActorRef;
use AzGuard\Kernel\Identity\PermissionKey;
use AzGuard\Kernel\Identity\PermissionPattern;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Panels\Internal\PanelRegistry;
use AzGuard\Panels\Panel;
use Closure;
use DateTimeImmutable;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Access\Application\Services\ExportEpochFencedCursor;
use FlexCrm\Modules\Access\Application\Services\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Application\Services\SignedTariffGate;
use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use FlexCrm\Modules\Access\Domain\ValueObjects\AuthzContextToken;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionCatalog;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\AccessScopeQueryFilter;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\ActiveRoleGrantCondition;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\EpochFenceReadGuard;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\FlexCrmAccessContext;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\OrgScopeResourceMatcher;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\Panels\FlexCrmAccessPanelProvider;
use FlexCrm\Modules\Access\Infrastructure\Persistence\PgEpochFenceRepository;
use FlexCrm\Modules\Organization\Domain\OrgIdentifier;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgAccessProof;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\VerticalRegistry;
use FlexCrm\Modules\VerticalHost\Infrastructure\Packman\CompiledVerticalRegistry;
use FlexCrm\Tests\CrmCore\Feature\AccessControl\AccessPipelinePostgresCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Group;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\Purpose;

require_once dirname(__DIR__).'/AccessControl/AzGuardRealSpiPipelineTest.php';

#[Group('pg-integration')]
final class WorkspaceIsolationTest extends AccessPipelinePostgresCase
{
    private const string PERMISSION = 'construction.sites.view';

    protected function setUp(): void
    {
        $this->startPostgres();
        $catalog = CompiledPermissionCatalog::fromArray(json_decode(
            file_get_contents(dirname(__DIR__, 5).'/architecture/manifests/access-catalog.json'), true, flags: JSON_THROW_ON_ERROR,
        ));
        $this->app->instance(CompiledPermissionCatalog::class, $catalog);
        $this->app->instance(VerticalRegistry::class, new CompiledVerticalRegistry());
        $canonical = new JcsCanonicalizer();
        $pair = sodium_crypto_sign_keypair();
        $payload = [
            'schema_version' => 2, 'key_id' => 'department', 'account_id' => self::ACCOUNT, 'policy_epoch' => 1,
            'billing_state' => 'active', 'base_plan' => ['purchased_seats' => 10], 'features' => ['org.holding_mode' => true],
            'limits' => ['org.departments.max' => 10],
            'expires_at' => gmdate('c', time() + 300), 'stale_until' => gmdate('c', time() + 600),
        ];
        $signature = sodium_crypto_sign_detached(SignedTariffGate::SNAPSHOT_DOMAIN_PREFIX.$canonical->canonicalizeValue($payload),
            sodium_crypto_sign_secretkey($pair));
        $payload['signature_ed25519'] = sodium_bin2base64($signature, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        $this->app->instance(SignedTariffGate::class, new SignedTariffGate(['department' => sodium_crypto_sign_publickey($pair)],
            static function (string $account) use ($canonical, $payload): string {
                self::assertSame(self::ACCOUNT, $account);

                return $canonical->canonicalizeValue($payload);
            }));
        sodium_memzero($pair);
    }

    public function testLiveSubtreePointPageAndCountOnlySeeTheChildWithMembership(): void
    {
        $departments = '/api/v1/org/departments';
        $childId = $this->admin->table('org.org_departments')->where('company_id', $this->foreignCompany)->value('id');
        $list = $this->request('GET', $departments);
        self::assertSame(200, $list->getStatusCode());
        self::assertStringContainsString('Mercury Operations', $list->getContent());
        self::assertStringNotContainsString('Mercury Foreign', $list->getContent());
        $hidden = $this->request('GET', $departments.'/'.$childId);
        self::assertSame(404, $hidden->getStatusCode());
        self::assertStringNotContainsString('Mercury Foreign', $hidden->getContent());

        $this->activeCompany = $this->foreignCompany;
        $secondId = UuidV7::generate();
        $label = OrgIdentifier::departmentLabel($secondId);
        $this->admin->table('org.org_departments')->insert([
            'id' => $secondId, 'company_id' => $this->foreignCompany, 'label' => $label,
            'path' => $label, 'name' => 'Mercury Foreign Branch',
        ]);
        $children = [$childId, $secondId];
        sort($children, SORT_STRING);
        $role = $this->seedRole('company_admin', [self::PERMISSION => ['scope' => 'holding_subtree',
            'fields' => ['default_mode' => 'hidden', 'fields' => ['id' => ['mode' => 'read_only']]]]]);
        // The root membership grants holding_all visibility even without a child membership.
        // This is a genuine empty branch under a non-empty SQL RLS frame.
        $this->assertChildVisible($role, []);
        $this->admin->table('org.org_company_members')->insert(['company_id' => $this->foreignCompany, 'user_id' => self::ACTOR]);
        $this->assertChildVisible($role, $children);
    }

    private function assertChildVisible(array $role, array $expected): void
    {
        $company = $this->foreignCompany;
        $access = $this->admin->table('access.acc_epoch_fence')->where('principal_type', 'user')
            ->where('principal_id', self::ACTOR)->where('company_id', $company)->value('access_epoch');
        $request = Request::create('/_access_fixture');
        $request->attributes->set(OrgAccessProof::class, new OrgAccessProof(
            self::ACCOUNT, $company, self::ACTOR, $role['id'], 'spa', self::ACTOR, (int) $access, 1, $this->epoch(),
            $role['permissions'], sessionEpoch: 1, roleRevision: $role['revision'], sessionKey: $role['key'],
        ));
        $this->app->instance('request', $request);
        $selection = $this->selection($this->scopeRef([
            'companyId' => $company, 'companyMode' => 'holding_all', 'orgEpoch' => (string) $this->epoch(),
            'activeRoleId' => $role['id'], 'activeRoleSlug' => $role['slug'],
        ]));
        $this->app->make(TenantRuntime::class)->run($selection, new Purpose('tenant:http'), function () use ($expected, $company): void {
            $fields = ['id', 'name'];
            $collection = $this->pipeline()->prepare(self::PERMISSION, $fields, feature: 'plan:base', collection: true);
            self::assertSame($expected === [] ? [] : [$company], $collection->companyScopeIds);
            self::assertSame(FieldPolicyMode::Hidden, $collection->fields->mode('name'));
            self::assertSame(FieldPolicyMode::ReadOnly, $collection->fields->mode('id'));
            $model = new class extends Model {
                protected $connection = 'tenant';
                protected $table = 'org.org_departments';
                protected $keyType = 'string';
                public $incrementing = false;
            };
            $rows = $this->pipeline()->execute($collection, static fn () => $model->newQuery()
                ->orderBy('id')->get(['id', 'company_id', 'name'])->toArray());
            self::assertCount(4, $rows);
            $predicates = (new FlexCrmAccessPanelProvider($this->app))->withReadSnapshot(
                $collection->connection, self::PERMISSION, 'plan:base', false, null,
                function (FlexCrmAccessContext $host) use ($model, $rows, $expected): array {
                    $panel = $this->app->make(AzGuard::class)->panel('crm')->inTenant(TenantRef::of('account', self::ACCOUNT));
                    $registry = $this->app->make(PanelRegistry::class);
                    $token = CodeStateToken::of('crm', $registry->buildId(), $registry->fingerprint('crm'));
                    $frame = new EvaluationFrame($panel->definition(), $panel->scope(), $token, new DateTimeImmutable(), ActorRef::of('user', self::ACTOR));
                    $request = AccessRequest::for(SubjectRef::of('user', self::ACTOR), PermissionKey::of('crm', self::PERMISSION));
                    $snapshot = $host->snapshot();
                    $permission = $snapshot['permissions'][self::PERMISSION];
                    $grant = Grant::of(PermissionPattern::of('crm', self::PERMISSION), 'dynamic_roles', $panel->scope(),
                        fields: $permission + [
                            'scope_company_id' => $host->claims()['company_id'],
                            'visible_company_ids' => $snapshot['visible_companies'],
                            'subtree_company_ids' => $snapshot['subtree_companies'],
                        ]);
                    foreach ($rows as $row) {
                        self::assertSame(in_array($row['id'], $expected, true), OrgScopeResourceMatcher::allows(
                            $host->claims(), $snapshot, $permission, self::PERMISSION, (object) $row,
                        ));
                    }

                    return [
                        $this->app->make(ActiveRoleGrantCondition::class)->predicate($request, $model::class, $frame, $grant),
                        $this->app->make(AccessScopeQueryFilter::class)->predicate($request, $model::class, $frame, $grant),
                    ];
                },
            );
            $this->pipeline()->execute($collection, static function () use ($collection, $predicates, $model, $rows, $expected): void {
                foreach ($predicates as $predicate) {
                    $query = (new PredicateCompiler())->constrain($model->newQuery(), $predicate)->orderBy('id');
                    self::assertSame(count($expected), (clone $query)->count());
                    self::assertSame($expected, (clone $query)->pluck('id')->all());
                    $first = (clone $query)->limit(1)->pluck('id')->all();
                    self::assertSame(array_slice($expected, 0, 1), $first);
                    $second = (clone $query)->where('id', '>', $first[0] ?? $rows[0]['id'])->limit(1)->pluck('id')->all();
                    self::assertSame(array_slice($expected, 1, 1), $second);
                    foreach ($rows as $row) {
                        $visible = in_array($row['id'], $expected, true);
                        $record = (clone $query)->whereKey($row['id'])->first(['id', 'name']);
                        self::assertSame($visible, $record !== null);
                        if ($visible) {
                            self::assertSame(['id' => $row['id']], (new FieldPolicyEnforcer())->sanitizeRecord(
                                'org.department', $record->toArray(), $collection->fields, isExportContext: true,
                            ));
                        }
                    }
                }
            });
            foreach ($rows as $row) {
                try {
                    $point = $this->pipeline()->prepare(self::PERMISSION, $fields, feature: 'plan:base', resource: $row);
                    self::assertSame($company, $row['company_id']);
                    self::assertContains($row['id'], $expected);
                    self::assertEquals($collection->fields, $point->fields);
                } catch (WireError $error) {
                    self::assertSame('authorization_denied', $error->errorCode);
                    self::assertNotContains($row['id'], $expected);
                }
            }
        });
    }

    public function testLiveReadFenceRejectsRevocationBeforeReturningExportAndCleansUpOutsideTx(): void
    {
        $role = $this->seedRole('company_admin', [self::PERMISSION => ['scope' => 'company', 'fields' => [
            'default_mode' => 'hidden', 'fields' => ['id' => ['mode' => 'read_only']],
        ]]]);
        $this->admin->table('access.acc_account_epochs')->insertOrIgnore(['account_id' => self::ACCOUNT, 'catalog_hash' => '0123456789abcdef']);
        $this->admin->table('access.acc_subject_epochs')->insertOrIgnore(['account_id' => self::ACCOUNT, 'actor_id' => self::ACTOR]);
        $panel = $this->app->make(AzGuard::class)->panel('crm')->definition();
        $fence = $this->app->make(EpochFenceReadGuard::class);
        $tenant = TenantRef::of('account', self::ACCOUNT);
        $this->assertFenceDenied($fence, $panel, $tenant);
        $this->asRole($role, function () use ($role, $panel, $fence, $tenant): void {
            $prepared = $this->pipeline()->prepare(self::PERMISSION, ['id', 'name'], feature: 'plan:base', collection: true);
            $db = $prepared->connection;
            $repository = new PgEpochFenceRepository($db);
            $epochs = $this->pipeline()->execute($prepared, static fn () => $fence->readFenced($panel,
                $tenant, static fn () => $repository->readVector(self::ACCOUNT, self::ACTOR)));
            $scoped = $this->app->make(ScopedDatabasePort::class);
            $scoped->run(function () use ($fence, $panel, $tenant): void {
                $this->assertFenceDenied($fence, $panel, TenantRef::of('account', UuidV7::generate()));
                $attributes = $this->app->make('request')->attributes;
                $proof = $attributes->get(OrgAccessProof::class);
                $attributes->remove(OrgAccessProof::class);
                try {
                    $this->assertFenceDenied($fence, $panel, $tenant);
                } finally {
                    $attributes->set(OrgAccessProof::class, $proof);
                }
            });
            $authz = AuthzContextToken::encodeAndSign($epochs + [
                'account_id' => self::ACCOUNT, 'actor_id' => self::ACTOR, 'company_id' => self::COMPANY, 'active_role_id' => $role['id'],
                'effective_permissions' => [self::PERMISSION], 'data_scopes' => [self::PERMISSION => 'company'], 'fls_policy_map' => [],
                'visible_company_ids' => [self::COMPANY], 'org_scope_ltree' => null, 'licensed_slots' => [], 'read_verticals' => [], 'write_verticals' => [],
            ], sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()));
            $temporary = tmpfile();
            self::assertIsResource($temporary);
            $events = [];
            $export = new ExportEpochFencedCursor(new FieldPolicyEnforcer(), $repository,
                fn (array $context, Closure $read): array => $this->pipeline()->execute($prepared, static fn () => $read()),
                static function (string $name, array $entry) use (&$events, $db): void {
                    self::assertSame(0, $db->transactionLevel());
                    $events[$name] = $entry;
                });
            try {
                $_ = $export->export($authz, 'workspace', 'org.department', $prepared->fields,
                    static function (?string $after, int $size) use ($db): array {
                        self::assertSame(1, $db->transactionLevel());
                        self::assertSame(500, $size);
                        $rows = $db->table('org.org_departments')->orderBy('id')->limit($size)->get(['id', 'name']);

                        return ['rows' => $rows->map(static fn (object $row) => (array) $row)->all(), 'next_cursor' => null];
                    },
                    function (array $rows) use ($db, $temporary): void {
                        self::assertSame(0, $db->transactionLevel());
                        self::assertSame(array_map(static fn ($id) => ['id' => $id], $this->departments), $rows);
                        fwrite($temporary, json_encode($rows, JSON_THROW_ON_ERROR));
                        self::assertSame(1, $this->admin->table('access.acc_subject_epochs')->where('account_id', self::ACCOUNT)
                            ->where('actor_id', self::ACTOR)->increment('app_seat_epoch'));
                    },
                    static function () use ($db, $temporary): void {
                        self::assertSame(0, $db->transactionLevel());
                        fclose($temporary);
                    }, sessionId: $role['session']);
                self::fail('A withdrawn export reached publication.');
            } catch (DomainProblem $problem) {
                self::assertSame(409, $problem->httpStatus());
                self::assertSame('access.epoch_fence_stale', $problem->errorCode);
            }
            self::assertFalse(is_resource($temporary));
            $event = $events[ExportEpochFencedCursor::AUDIT_EVENT_ABORTED];
            self::assertSame(self::ACTOR, $event['actor_id']);
            self::assertSame(1, $event['aborted_at_page']);
            self::assertSame('app_seat_epoch', $event['stale_dimension']);
            self::assertSame(1, $this->admin->table('access.acc_user_role_assignments')
                ->where('id', $role['assignment'])->update(['revoked_at' => now()]));
            $scoped->run(fn () => $this->assertFenceDenied($fence, $panel, $tenant));
        });
        $this->assertFenceDenied($fence, $panel, $tenant);
        $replacement = $this->seedRole('employee', [self::PERMISSION => ['scope' => 'company']]);
        $this->asRole($replacement, function () use ($fence, $panel, $tenant, $replacement): void {
            $fresh = $this->pipeline()->prepare(self::PERMISSION, ['id'], feature: 'plan:base', collection: true);
            $actual = $this->pipeline()->execute($fresh, fn () => $fence->readFenced($panel, $tenant,
                fn () => $this->app->make(ScopedDatabasePort::class)->scope()->activeRoleId));
            self::assertSame($replacement['id'], $actual);
        });
    }

    private function assertFenceDenied(EpochFenceReadGuard $guard, Panel $panel, TenantRef $tenant): void
    {
        try {
            $guard->readFenced($panel, $tenant, static fn () => self::fail('A denied read reached the reader.'));
            self::fail('An unverified authority was accepted.');
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
            self::assertSame('access.consistency_error', $problem->errorCode);
        }
    }
}
