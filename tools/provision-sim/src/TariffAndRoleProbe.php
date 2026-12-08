<?php

declare(strict_types=1);

namespace FlexCrm\Tools\ProvisionSim;

use FlexChassis\Kernel\Problem\DomainProblem;
use App\Tenancy\OrgScopeExtensionDecoder;
use AzGuard\AzGuard;
use AzGuard\Exceptions\Authorization\VisibilityNotSupportedException;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\TenantRef;
use Closure;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Runtime\Http\ContextRequestBoundaryMiddleware;
use FlexChassis\Runtime\PostgresIdentity;
use FlexChassis\Runtime\Tenancy\TenantBindingAdapter;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\Panels\CrmUserSubject;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\Panels\FlexCrmAccessPanelProvider;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\TenantDynamicConnectionResolver;
use FlexCrm\Modules\Organization\Infrastructure\Entitlements\Ed25519SnapshotVerifier;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgAccessProof;
use Illuminate\Container\Container;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use PDO;
use RuntimeException;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\ExtensionRef;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Laravel\Http\ContextRequestBoundary;

final class TariffAndRoleProbe
{
    private const array FIELDS = ['salary', 'cost_price', 'margin', 'contact', 'contact.phone'];
    private const string TRACE = '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01';

    public function verifyConnection(PDO $pdo, string $database, string $role): void
    {
        PostgresIdentity::verify($pdo, $database, $role, restricted: true);
        if (intdiv((int) $pdo->query('SHOW server_version_num')->fetchColumn(), 10000) !== 19) {
            throw new RuntimeException('Simulation verification requires PostgreSQL 19.');
        }
    }

    /** Read fixture evidence on the already verified maintenance connection. */
    public function fixtures(PDO $pdo, object $account): array
    {
        $pdo->beginTransaction();
        try {
            $pdo->exec('SET TRANSACTION READ ONLY');
            $pdo->prepare(<<<'SQL'
                SELECT pg_catalog.set_config('flexcrm.account_id', ?, true),
                       pg_catalog.set_config('flexcrm.actor_id', ?, true),
                       pg_catalog.set_config('flexcrm.company_id', '', true),
                       pg_catalog.set_config('flexcrm.company_mode', 'system', true),
                       pg_catalog.set_config('flexcrm.visible_company_ids', '{}', true),
                       pg_catalog.set_config('flexcrm.active_role_id', '', true),
                       pg_catalog.set_config('flexcrm.active_role_slug', '', true)
                SQL)->execute([$account->account_id, $account->owner_identity_id]);

            return [
                'snapshot' => $pdo->query('SELECT * FROM org.org_entitlement_cache WHERE id = 1')->fetch(PDO::FETCH_OBJ),
                'owner_assigned' => $this->ownerAssigned($pdo, $account),
                'system_roles' => $pdo->query('SELECT code, id FROM access.acc_roles WHERE is_system AND deleted_at IS NULL
                    AND NOT is_archived')->fetchAll(PDO::FETCH_KEY_PAIR),
                'grants' => $pdo->query("SELECT r.code, p.field_policy_json FROM access.acc_role_permissions p
                    JOIN access.acc_roles r ON r.id = p.role_id WHERE r.is_system AND r.deleted_at IS NULL
                    AND NOT r.is_archived AND p.permission_key = 'crm.deal.view' AND p.effect = 'allow'")->fetchAll(PDO::FETCH_KEY_PAIR),
                'clones' => $pdo->query('SELECT clone.code, template.code FROM access.acc_roles clone
                    JOIN access.acc_roles template ON template.id = clone.cloned_from_role_id
                    WHERE template.is_system AND NOT clone.is_system AND NOT clone.is_archived AND clone.deleted_at IS NULL')
                    ->fetchAll(PDO::FETCH_KEY_PAIR),
                'sessions' => $pdo->query(<<<'SQL'
                    SELECT s.principal_id, s.active_role_id, s.session_key, s.session_epoch, f.access_epoch, s.company_id, u.email,
                           r.code AS role_code, r.id AS target_id, r.role_revision AS target_revision,
                           pg_catalog.to_json(ARRAY(SELECT p.permission_key FROM access.acc_role_permissions p
                                WHERE p.role_id = r.id AND p.effect = 'allow' ORDER BY p.permission_key))::text AS permissions
                    FROM access.acc_active_role_sessions s
                    JOIN org.org_users u ON u.id = s.principal_id AND u.status = 'active'
                         AND u.deleted_at IS NULL AND u.seat_state = 'active'
                    JOIN access.acc_user_role_assignments a ON a.principal_type = s.principal_type
                         AND a.principal_id = s.principal_id AND a.company_id = s.company_id
                         AND a.revoked_at IS NULL AND (a.expires_at IS NULL OR a.expires_at > pg_catalog.clock_timestamp())
                    JOIN access.acc_roles r ON r.id = a.role_id AND r.is_system AND NOT r.is_archived AND r.deleted_at IS NULL
                    JOIN access.acc_epoch_fence f ON f.principal_type = s.principal_type
                         AND f.principal_id = s.principal_id AND f.company_id = s.company_id
                    WHERE s.principal_type = 'user' AND s.channel = 'web_session' AND s.invalidated_at IS NULL
                      AND (s.expires_at IS NULL OR s.expires_at > pg_catalog.clock_timestamp())
                      AND r.code IN ('company_owner', 'company_admin', 'accountant')
                    ORDER BY s.session_key, r.code
                    SQL)->fetchAll(PDO::FETCH_ASSOC),
            ];
        } finally {
            $pdo->rollBack();
        }
    }

    private function ownerAssigned(PDO $pdo, object $account): bool
    {
        $statement = $pdo->prepare(<<<'SQL'
            SELECT EXISTS (
                SELECT FROM access.acc_user_role_assignments a JOIN access.acc_roles r ON r.id = a.role_id
                JOIN org.org_users u ON u.id = a.principal_id
                WHERE a.principal_id = ? AND a.company_id = ? AND a.principal_type = 'user' AND a.revoked_at IS NULL
                  AND a.expires_at IS NULL AND r.code = 'company_owner' AND r.is_system AND NOT r.is_archived
                  AND u.is_company_owner AND u.status = 'active' AND u.deleted_at IS NULL AND u.seat_state = 'active'
            )
            SQL);
        $statement->execute([$account->owner_identity_id, $account->saga['receipt']['primary_company_id']]);

        return $statement->fetchColumn() === true;
    }

    public function verify(
        ProvisionSimTenantHttp $http, array $preset, array $command, object $account, string $company, int $orgEpoch, array $fixtures,
    ): array {
        $spec = $this->accountSpec($preset, $command);
        $row = $fixtures['snapshot'];
        $ownerRole = $fixtures['system_roles']['company_owner'] ?? null;
        $proof = $ownerRole !== null && $fixtures['owner_assigned']
            ? new OrgAccessProof($account->account_id, $company, $account->owner_identity_id, $ownerRole, 'assertion',
                $account->owner_identity_id, 1, (int) ($row->policy_epoch ?? 1), $orgEpoch, ['org.company.view', 'org.company.create'])
            : null;
        $read = $proof === null
            ? ['status' => null, 'body' => []]
            : $http->request($proof, 'company_owner', 'GET', '/api/v1/org/companies');
        $failures = $proof === null ? ['company_owner_assignment_missing'] : [];
        try {
            $tariff = $this->tariff($http, $account->account_id, $proof, $spec, $preset, $row);
        } catch (WireError $error) {
            $failures[] = $error->errorCode;
            $tariff = false;
        }
        $roleCodes = array_keys($fixtures['system_roles']);
        sort($roleCodes);
        $expectedCodes = $preset['system_roles'];
        sort($expectedCodes);
        $catalog = $roleCodes === $expectedCodes;
        try {
            $switch = $catalog && $proof !== null && (isset($spec['role_switch_actor'])
                ? $this->switchRoles($http, $proof, $fixtures, $spec, $command['operation_id'])
                : $this->proveUnassignedRoleDenied($http, $proof, $fixtures));
        } catch (WireError $error) {
            $failures[] = $error->errorCode;
            $switch = false;
        } catch (VisibilityNotSupportedException $error) {
            $failures[] = 'role_visibility_unavailable:'.$error->reason;
            $switch = false;
        }
        $fls = $catalog && $proof !== null
            && $this->fieldPolicy($http->app->make(FieldPolicyEnforcer::class), $fixtures['grants'])
            && $this->searchAntiOracle($http, $proof);
        if (!$tariff) {
            $failures[] = 'tariff_gate_evidence_failed';
        }
        if (!$catalog) {
            $failures[] = 'system_role_catalog_missing_or_incomplete';
        }
        if (!$switch) {
            $failures[] = 'role_switch_evidence_failed';
        }
        if (!$fls) {
            $failures[] = 'fls_anti_oracle_evidence_failed';
        }

        return $read + [
            'tariff_gates_verified' => $tariff,
            'role_switch_verified' => $switch,
            'fls_anti_oracle_verified' => $fls,
            'security_failures' => $failures,
        ];
    }

    private function accountSpec(array $preset, array $command): array
    {
        $slug = $command['account']['slug'];
        foreach ($preset['accounts'] as $spec) {
            if (str_starts_with($slug, $spec['slug_prefix'].'-')) {
                return $spec;
            }
        }

        throw new RuntimeException('The provisioned account does not match the recorded preset.');
    }

    private function tariff(
        ProvisionSimTenantHttp $http, string $accountId, ?OrgAccessProof $proof, array $spec, array $preset, object|false $row,
    ): bool {
        if ($row === false || $row->account_id !== $accountId) {
            return false;
        }
        $claims = $http->app->make(Ed25519SnapshotVerifier::class)->verify(
            $accountId, $row->payload_jcs, $row->ed25519_sig, $row->key_id,
        );
        $plan = $spec['plan'] ?? $preset;
        $slots = [];
        foreach ($claims->slots as $name => $slot) {
            if ($slot->state !== 'active') {
                return false;
            }
            $slots[$name === 'base:plan' ? 'plan' : $name] = $slot->plan_version;
        }
        ksort($slots);
        $expected = $spec['tariff_slots'];
        ksort($expected);
        $now = time();
        if ($slots !== $expected || $claims->org_mode !== $spec['org_mode'] || $claims->policy_epoch !== (int) $row->policy_epoch
            || strtotime($claims->issued_at) > $now || strtotime($claims->expires_at) <= $now) {
            return false;
        }
        foreach ($plan['quota_overrides'] as $key => $limit) {
            if (!property_exists($claims->limits, $key) || $claims->limits->{$key} !== $limit) {
                return false;
            }
        }
        foreach ($plan['expected_features'] as $key => $enabled) {
            if (($claims->features->{$key} ?? null) !== $enabled) {
                return false;
            }
        }
        if ($preset['name'] !== 'solo_basic') {
            return true;
        }

        if ($proof === null) {
            return false;
        }
        $response = $http->request($proof, 'company_owner', 'POST', '/api/v1/org/companies',
            ['name' => 'Simulation qualification', 'kind' => 'legal_entity']);
        $collaborationDenied = $http->within($proof, 'company_owner', static function (Application $app) use ($proof): bool {
            try {
                $app->make(TariffGatePort::class)->requireFeature($proof->accountId, 'vaulter.collab', true, $proof->policyEpoch);
            } catch (WireError $error) {
                return $error->status === 403 && $error->errorCode === 'tariff_feature_disabled';
            }

            return false;
        });

        return $response['status'] === 403 && ($response['body']['error_code'] ?? null) === 'tariff_feature_disabled'
            && $collaborationDenied;
    }

    private function switchRoles(
        ProvisionSimTenantHttp $http, OrgAccessProof $account, array $fixtures, array $spec, string $operationId,
    ): bool {
        if (array_diff_assoc($spec['cloned_roles'], $fixtures['clones']) !== []) {
            return false;
        }
        $actor = array_column($spec['members'], null, 'key')[$spec['role_switch_actor']];
        [$local, $domain] = explode('@', $actor['email'], 2);
        $email = $local.'+'.str_replace('-', '', $operationId).'@'.$domain;
        $bySession = [];
        foreach ($fixtures['sessions'] as $row) {
            if ($row['email'] === $email && $row['company_id'] === $account->companyId) {
                $bySession[$row['session_key']][$row['role_code']] = $row;
            }
        }
        foreach ($bySession as $roles) {
            if (isset($roles['company_admin'], $roles['accountant'])) {
                return $this->roundTrip($http, $account, $roles['company_admin'], $roles['accountant']);
            }
        }

        return false;
    }

    private function proveUnassignedRoleDenied(ProvisionSimTenantHttp $http, OrgAccessProof $account, array $fixtures): bool
    {
        foreach ($fixtures['sessions'] as $row) {
            if ($row['principal_id'] !== $account->actorId || $row['company_id'] !== $account->companyId
                || $row['role_code'] !== 'company_owner' || $row['active_role_id'] !== $row['target_id']) {
                continue;
            }

            $owner = $this->sessionProof($account, $row, (int) $row['session_epoch'], (int) $row['access_epoch']);
            $response = $this->switch($http, $owner, 'company_owner', $fixtures['system_roles']['accountant']);

            return $response['status'] === 403 && ($response['body']['error_code'] ?? null) === 'role_inactive';
        }

        return false;
    }

    private function roundTrip(ProvisionSimTenantHttp $http, OrgAccessProof $account, array $admin, array $accountant): bool
    {
        if ($admin['active_role_id'] !== $admin['target_id']) {
            return false;
        }
        $before = $this->sessionProof($account, $admin, (int) $admin['session_epoch'], (int) $admin['access_epoch']);
        if (!$http->administrator($before)) {
            return false;
        }
        $next = $this->switch($http, $before, 'company_admin', $accountant['target_id']);
        if ($next['status'] !== 200) {
            return false;
        }
        $restricted = $this->sessionProof($account, $accountant, $before->sessionEpoch + 1, $before->accessEpoch + 1);
        try {
            $stale = $http->request($restricted, 'accountant', 'GET', '/api/v1/access/effective-permissions',
                headers: ['X-Active-Role-Id' => $before->roleId]);
            $denied = $http->request($restricted, 'accountant', 'GET', '/api/v1/org/departments');

            $isolated = ($next['body']['active_role_id'] ?? null) === $restricted->roleId
                && ($next['body']['session_epoch'] ?? null) === $restricted->sessionEpoch
                && $stale['status'] === 409 && ($stale['body']['error_code'] ?? null) === 'active_role_mismatch'
                && $denied['status'] === 403 && ($denied['body']['error_code'] ?? null) === 'ability_required';
            if ($isolated) {
                $first = $http->dealStages($restricted, 'accountant');
                $isolated = $first === ['won'] && $http->dealStages($restricted, 'accountant') === $first;
            }
        } finally {
            $restored = $this->switch($http, $restricted, 'accountant', $before->roleId);
        }

        return $isolated && $restored['status'] === 200 && ($restored['body']['active_role_id'] ?? null) === $before->roleId
            && ($restored['body']['session_epoch'] ?? null) === $restricted->sessionEpoch + 1
            && $http->administrator($this->sessionProof($account, $admin, $restricted->sessionEpoch + 1, $restricted->accessEpoch + 1));
    }

    private function sessionProof(OrgAccessProof $account, array $role, int $session, int $access): OrgAccessProof
    {
        return new OrgAccessProof(
            $account->accountId, $role['company_id'], $role['principal_id'], $role['target_id'], 'spa', $role['principal_id'],
            $access, $account->policyEpoch, $account->orgEpoch, json_decode($role['permissions'], true, flags: JSON_THROW_ON_ERROR),
            sessionEpoch: $session, roleRevision: (int) $role['target_revision'], sessionKey: $role['session_key'],
        );
    }

    private function switch(ProvisionSimTenantHttp $http, OrgAccessProof $proof, string $slug, string $target): array
    {
        return $http->request($proof, $slug, 'POST', '/api/v1/auth/switch-role',
            ['company_id' => $proof->companyId, 'role_id' => $target], ['X-Active-Role-Id' => $proof->roleId]);
    }

    private function fieldPolicy(FieldPolicyEnforcer $fields, array $grants): bool
    {
        if (!isset($grants['department_head'], $grants['accountant'])) {
            return false;
        }
        $records = ['cost_price' => '11', 'margin' => '12', 'contact' => ['phone' => '+79990001234']];
        foreach (['accountant' => ['contact.phone', '***1234'], 'department_head' => ['cost_price', '+79990001234']]
            as $role => [$queryField, $phone]) {
            $policy = ResolvedFieldPolicy::resolve(self::FIELDS, json_decode($grants[$role], true, flags: JSON_THROW_ON_ERROR));
            $projected = $fields->projectRead($policy, $records);
            if (($projected['contact']['phone'] ?? null) !== $phone
                || ($role === 'department_head' && (isset($projected['margin']) || isset($projected['cost_price'])))) {
                return false;
            }
            try {
                $fields->assertWrite($policy, ['margin' => '13']);

                return false;
            } catch (WireError $error) {
                if ($error->status !== 403 || $error->errorCode !== 'field_write_forbidden') {
                    return false;
                }
            }
            foreach ([$queryField, 'nonexistent_field'] as $field) {
                try {
                    $fields->assertQuery($policy, ['filter' => [$field => ['eq' => '13']]]);

                    return false;
                } catch (WireError $error) {
                    if ($error->status !== 400 || $error->errorCode !== 'invalid_query_field') {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    private function searchAntiOracle(ProvisionSimTenantHttp $http, OrgAccessProof $proof): bool
    {
        $bodies = [];
        foreach (['cost_price', 'contact.phone', 'nonexistent_field'] as $field) {
            $response = $http->request($proof, 'company_owner', 'GET',
                '/api/v1/search?q=qualification&types=company&field='.rawurlencode($field), headers: ['traceparent' => self::TRACE]);
            if ($response['status'] !== 400 || ($response['body']['error_code'] ?? null) !== 'invalid_query_field') {
                return false;
            }
            $bodies[] = $response['raw'];
        }

        return count(array_unique($bodies)) === 1;
    }

    public function inTenant(string $root, Connection $cpDb, object $account, array $cluster, Closure $work): array
    {
        return ProvisionSimTenantHttp::run($root, $cpDb, $account, $cluster, $work);
    }

}

final class ProvisionSimTenantHttp
{
    public int $authorityTransactionErrors = 0;

    public function __construct(public readonly Application $app, private readonly object $account) {}

    public static function run(string $root, Connection $cpDb, object $account, array $cluster, Closure $work): array
    {
        $autoload = $root.'/apps/crm/vendor/autoload.php';
        if (is_file($autoload)) {
            require_once $autoload;
        }
        $previous = Container::getInstance();
        $previousFacade = Facade::getFacadeApplication();
        $cpWasLogging = $cpDb->logging();
        $cpBefore = count($cpDb->getQueryLog());

        try {
            $crm = require $root.'/apps/crm/bootstrap/app.php';
            [$signed, $publicKey] = ProvisionSimTenantHttp::signRoute($account, $cluster['direct_host']);
            $crm->booting(static function (Application $crm) use ($cluster, $publicKey): void {
                $crm->instance(TenantBindingAdapter::class, new TenantBindingAdapter(['provision-sim' => $publicKey]));
                $crm->make('config')->set([
                    'app.key' => 'base64:'.base64_encode(random_bytes(32)),
                    'cache.stores.central' => ['driver' => 'array'],
                    'database.connections.pgsql.username' => 'crm_core_runtime',
                    'database.connections.tenant_http.password' => $cluster['runtime']['password'],
                    'database.connections.tenant_http.sslmode' => $cluster['sslmode'] ?? 'verify-full',
                ]);
            });
            $crm->make(ConsoleKernel::class)->bootstrap();
            $crm->make('config')->set('database.connections.central', $cpDb->getConfig());
            $crm->make('cache')->store('central')->put('tenant-route:v1:'.$account->account_id, [
                'state' => 'active', 'resource_ref' => $account->resource_ref, 'incarnation' => $account->incarnation,
                'route_revision' => $account->route_revision, 'recovery_generation' => $account->recovery_generation, 'signed_route' => $signed,
            ], 60);

            $cpQueries = 0;
            $crm->make('events')->listen(QueryExecuted::class, static function (QueryExecuted $event) use (&$cpQueries, $cpDb): void {
                if ($event->connection->getDatabaseName() === $cpDb->getDatabaseName()
                    || in_array($event->connectionName, ['central', 'control_plane', 'tenant_pg_catalog'], true)) {
                    ++$cpQueries;
                }
            });
            $cpDb->enableQueryLog();
            $http = new ProvisionSimTenantHttp($crm, $account);
            $crm->make(ExceptionHandler::class)->reportable($http->recordAuthorityError(...));
            $result = $work($http);

            return $result + ['cp_queries' => $cpQueries + count($cpDb->getQueryLog()) - $cpBefore,
                'authority_transaction_errors' => $http->authorityTransactionErrors];
        } finally {
            if (!$cpWasLogging) {
                $cpDb->disableQueryLog();
                $cpDb->flushQueryLog();
            }
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($previousFacade);
            Container::setInstance($previous);
        }
    }

    public function request(OrgAccessProof $proof, string $role, string $method, string $uri, array $body = [], array $headers = []): array
    {
        $request = Request::create($uri, $method, server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'],
            content: json_encode((object) $body, JSON_THROW_ON_ERROR));
        $request->headers->add($headers + ['Idempotency-Key' => UuidV7::generate()]);
        $request->attributes->set(OrgAccessProof::class, $proof);
        $request->attributes->set(Selection::class, $this->selection($proof, $role));
        $kernel = $this->app->make(HttpKernel::class);
        $kernel->setGlobalMiddleware(array_values(array_diff($kernel->getGlobalMiddleware(), [ContextRequestBoundaryMiddleware::class])));
        $response = $this->app->make(ContextRequestBoundary::class)->handle($request, $kernel);
        $kernel->terminate($request, $response);
        $raw = (string) $response->getContent();
        if (str_contains($raw, 'authority_transaction')) {
            ++$this->authorityTransactionErrors;
        }

        return ['status' => $response->getStatusCode(), 'body' => json_decode($raw, true, flags: JSON_THROW_ON_ERROR), 'raw' => $raw];
    }

    public function recordAuthorityError(\Throwable $error): void
    {
        do {
            if (str_contains($error->getMessage(), 'authority_transaction') || ($error instanceof DomainProblem && $error->errorCode === 'access.authority_in_open_transaction')) {
                ++$this->authorityTransactionErrors;

                return;
            }
        } while (($error = $error->getPrevious()) !== null);
    }

    public function within(OrgAccessProof $proof, string $role, Closure $work): mixed
    {
        $request = Request::create('/api/v1/org/companies', 'POST');
        $request->attributes->set(OrgAccessProof::class, $proof);
        $previous = $this->app->bound('request') ? $this->app->make('request') : null;
        $this->app->instance('request', $request);
        try {
            return $this->app->make(TenantRuntime::class)->run($this->selection($proof, $role), new Purpose('tenant:http'),
                fn (): mixed => $work($this->app));
        } finally {
            if ($previous === null) {
                $this->app->forgetInstance('request');
            } else {
                $this->app->instance('request', $previous);
            }
        }
    }

    public function administrator(OrgAccessProof $proof): bool
    {
        return $this->request($proof, 'company_admin', 'GET', '/api/v1/org/departments')['status'] === 200
            && $this->within($proof, 'company_admin', static function (Application $app) use ($proof): bool {
                try {
                    $pipeline = $app->make(AccessPipeline::class);
                    for ($i = 0; $i < 2; ++$i) {
                        if ($pipeline->prepare('org.department.view', [])->activeRoleId !== $proof->roleId) {
                            return false;
                        }
                    }

                    return true;
                } catch (WireError) {
                    return false;
                }
            }) && $this->dealStages($proof, 'company_admin') === ['new', 'won'];
    }

    /** @return list<string> */
    public function dealStages(OrgAccessProof $proof, string $role): array
    {
        return $this->within($proof, $role, static function (Application $app) use ($proof): array {
            $db = $app->make(TenantDynamicConnectionResolver::class)->connection();
            $pipeline = $app->make(AccessPipeline::class);
            $auth = $pipeline->prepare('crm.deal.view', ['stage'], collection: true);
            $query = (new FlexCrmAccessPanelProvider($app))->withReadSnapshot($db, 'crm.deal.view', null, false, null,
                static function () use ($app, $db, $proof) {
                    $tenant = TenantRef::of('account', $proof->accountId);
                    $panel = $app->make(AzGuard::class)->panel('crm')->inTenant($tenant);
                    $subject = (new CrmUserSubject())->forceFill(['id' => $proof->actorId]);
                    $subject->exists = true;
                    $model = new class extends Model {
                        protected $connection = 'tenant';
                        protected $table = 'provision_sim_deals';
                    };
                    $rows = $db->query()->selectRaw('?::uuid company_id, ?::text stage', [$proof->companyId, 'new'])
                        ->unionAll($db->query()->selectRaw('?::uuid, ?::text', [$proof->companyId, 'won']));

                    return $panel->visibility()->visibleTo($panel->definition(), $model->newQuery()->fromSub($rows, 'provision_sim_deals'),
                        $subject, 'crm.deal.view', AccessScope::in($tenant));
                });

            return $pipeline->execute($auth, static fn (): array => $query->orderBy('stage')->pluck('stage')->all());
        });
    }

    private function selection(OrgAccessProof $proof, string $role): Selection
    {
        if ($proof->accountId !== $this->account->account_id) {
            throw new RuntimeException('Simulation admission does not match the tenant route.');
        }

        return Selection::tenant(
            new IsolationIdentity('account', $proof->accountId), new ProfileRef('laravel-pg-database', 1),
            [new ExtensionRef(OrgScopeExtensionDecoder::TYPE, 1, true, [
                'companyId' => $proof->companyId, 'companyMode' => 'scoped', 'actorId' => $proof->actorId,
                'activeRoleId' => $proof->roleId, 'activeRoleSlug' => $role, 'orgEpoch' => (string) $proof->orgEpoch,
            ])],
            new BindingExpectation($this->account->resource_ref, $this->account->incarnation, $this->account->route_revision),
        );
    }

    public static function signRoute(object $account, string $host): array
    {
        $route = [
            'cluster_id' => $account->cluster_id, 'database' => $account->database_name, 'host' => $host, 'port' => 5432,
            'incarnation' => $account->incarnation, 'key_id' => 'provision-sim', 'recovery_generation' => $account->recovery_generation,
            'resource_ref' => $account->resource_ref, 'route_revision' => $account->route_revision, 'expires_at' => time() + 60,
        ];
        $key = sodium_crypto_sign_keypair();
        try {
            $json = (new JcsCanonicalizer())->canonicalize(json_encode($route, JSON_THROW_ON_ERROR), zeroFloat: true);
            $route['signature'] = sodium_bin2base64(
                sodium_crypto_sign_detached("tenant-route-descriptor/v1\0".$json, sodium_crypto_sign_secretkey($key)),
                SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING,
            );

            return [$route, sodium_bin2base64(sodium_crypto_sign_publickey($key), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING)];
        } finally {
            sodium_memzero($key);
        }
    }
}
