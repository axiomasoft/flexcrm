<?php

declare(strict_types=1);

namespace FlexCrm\Tools\ProvisionSim;

use FlexChassis\Outbox\Intent\UuidV7;
use FlexChassis\Testing\TestGuardConfig;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\GlobalIdentity\Contracts\SignedIdentityTokens;
use FlexCrm\Modules\GlobalIdentity\Contracts\SigningKeys;
use FlexCrm\Modules\GlobalIdentity\Contracts\TenantInvitationAcceptor;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\Ed25519TokenCodec;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\IdentityDatabase;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\IdentityEvents;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\IdentityService;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\InvitationService;
use FlexCrm\Modules\Provisioning\Application\ProvisionAccountHandler;
use FlexCrm\Modules\Provisioning\Application\SagaWatchdogService;
use FlexCrm\Modules\Provisioning\Infrastructure\PostCloneVerifier;
use FlexCrm\Modules\Provisioning\Infrastructure\ProvisioningServiceProvider;
use FlexCrm\Modules\Provisioning\Infrastructure\ProvisioningWireCodec;
use FlexCrm\Modules\Provisioning\Infrastructure\TenantDatabaseCloner;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Application;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Executes live 12-state ProvisionAccountCommand sagas for P2.8 simulation presets,
 * and seeds L2/L3 organizational trees and shared H1-H4 actors.
 */
final class ProvisionSimRunner
{
    /** @var list<array{account_id: string, db_name: string}> */
    private array $tracked = [];

    private bool $completed = false;
    private bool $cleanupRegistered = false;
    private ?TestGuardConfig $guardConfig = null;
    private ?Application $app = null;
    private ?Connection $cpDb = null;
    private string $runId = '';

    public function __construct(
        private readonly string $rootPath,
        private readonly PresetRegistry $registry,
    ) {}

    /** @return array<string, mixed> */
    public function run(string $presetName, ?string $explicitProfile = null): array
    {
        if (!class_exists(ProvisioningWireCodec::class)) {
            require_once $this->rootPath.'/modules/control-plane/Provisioning/src/Presentation/Http/ProvisionAccountRequest.php';
        }
        $profile = $this->registry->profile($explicitProfile);
        $preset = $this->registry->get($presetName, $profile);
        $this->guardConfig = TestGuardConfig::forPrefix('flexcrm');
        $this->runId = $this->guardConfig->runId();
        $this->completed = false;
        $this->tracked = [];

        $this->guardConfig->assertEnvironmentAndHost(DirectPdoRlsProbe::envOr('DB_HOST', '127.0.0.1'));
        if (!method_exists(TenantDatabaseCloner::class, 'simulationRunId')) {
            throw new RuntimeException('The live cloner does not support simulation names and ownership tagging.');
        }
        $app = $this->app = ProvisionSimTeardown::bootControlPlane($this->rootPath);
        $this->cpDb = $app->make('db')->connection('control_plane');
        foreach ($this->cpDb->table('provisioning.tenant_pg_clusters')->where('status', 'active')->pluck('id') as $clusterId) {
            ProvisionSimTeardown::clusterHost($app, $this->cpDb, $this->guardConfig, $clusterId);
        }
        $this->registerCleanupHandlers();

        if (!$app->getProvider(ProvisioningServiceProvider::class)) {
            $app->register(ProvisioningServiceProvider::class);
        }
        $handler = $app->make(ProvisionAccountHandler::class);
        $watchdog = $app->make(SagaWatchdogService::class);
        $provisioned = $accountsByKey = [];

        try {
            foreach ($preset['accounts'] as $spec) {
                $record = $this->provisionOneAccount($preset, $spec, $handler, $watchdog);
                $provisioned[] = $record;
                $accountsByKey[(string) $spec['account_key']] = $record;
            }
            $sharedActors = $this->seedSharedActors($preset['shared_actors'], $accountsByKey);
            $this->completed = true;

            return ['ok' => true, 'preset' => $presetName, 'profile' => $profile, 'funding_mode' => $preset['funding_mode'], 'run_id' => $this->runId, 'account_ids' => array_column($provisioned, 'account_id'), 'accounts' => $provisioned, 'shared_actors' => $sharedActors];
        } catch (Throwable $e) {
            $this->rollbackTracked();
            throw $e;
        }
    }

    /**
     * @param  array<string, mixed>  $preset
     * @param  array<string, mixed>  $spec
     * @return array<string, mixed>
     */
    private function provisionOneAccount(array $preset, array $spec, ProvisionAccountHandler $handler, SagaWatchdogService $watchdog): array
    {
        $operationId = UuidV7::generate();
        $suffix = substr(bin2hex(random_bytes(3)), 0, 6);
        $signupKey = sprintf('sim:%s:%s:%s:%s', $preset['name'], $spec['account_key'], $this->runId, $suffix);
        $payload = $this->registry->buildCommandPayload($preset, $spec, $operationId, $signupKey, $this->runId.'-'.$suffix, true);

        $command = ProvisioningWireCodec::fromCanonical(ProvisioningWireCodec::canonical(json_encode($payload, JSON_THROW_ON_ERROR)));
        $receipt = $handler->admit($command, '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01');

        $sagaId = $receipt->toArray()['saga_id'];
        for ($tick = 0; $tick < 32 && !$receipt->completed(); ++$tick) {
            $watchdog->tick(16, $sagaId);
            $receipt = $handler->status($sagaId);
            $status = $receipt->toArray(status: true);
            if ($status['state'] === 'FAILED_COMPENSATED') {
                throw new RuntimeException(sprintf('Provisioning saga %s failed: %s.', $sagaId, $status['last_error_code'] ?? 'unknown'));
            }
        }
        if (!$receipt->completed()) {
            throw new RuntimeException(sprintf('Provisioning saga %s stalled in %s.', $sagaId, $receipt->toArray()['state']));
        }

        $completed = $receipt->toArray();
        $accountId = $completed['account_id'];
        $database = $completed['db_name'];
        ProvisionSimTeardown::assertAccountTarget($this->guardConfig, $database);
        $this->tracked[] = ['account_id' => $accountId, 'db_name' => $database];
        $topology = $this->seedAccountTopology($accountId, $operationId, $spec);

        return [
            'account_key' => $spec['account_key'],
            'account_id' => $accountId,
            'db_name' => $database,
            'incarnation' => $completed['incarnation'],
            'operation_id' => $operationId,
            'signup_key' => $signupKey,
        ] + $topology;
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return array{owner_identity_id: string, company_ids: array<string, string>, department_ids: array<string, string>, member_ids: array<string, string>}
     */
    private function seedAccountTopology(string $accountId, string $operationId, array $spec): array
    {
        $ownerId = (string) ($this->cpDb->table('provisioning.cp_accounts')->where('id', $accountId)->value('owner_identity_id') ?? '');
        if ($ownerId === '') {
            throw new RuntimeException(sprintf('Missing owner_identity_id for "%s".', $accountId));
        }
        $companyMap = $deptMap = [];
        $memberMap = ['owner' => $ownerId];
        $resolvedMembers = [];
        $identities = new IdentityService(new IdentityDatabase(), new IdentityEvents());
        foreach ($spec['members'] as $member) {
            [$local, $domain] = explode('@', $member['email'], 2);
            $member['email'] = $local.'+'.str_replace('-', '', $operationId).'@'.$domain;
            $id = $identities->create($member['email'], $member['full_name'], null, null);
            $this->ensureMembership($id, $accountId);
            $resolvedMembers[] = $member + ['identity_id' => $id];
            $memberMap[(string) $member['key']] = $id;
        }

        $pdo = $this->openTenantMaintenancePdo($accountId);
        $this->inTenantTx($pdo, $accountId, $ownerId, function () use ($pdo, $spec, $ownerId, $resolvedMembers, &$companyMap, &$deptMap): void {
            $companies = $pdo->query('SELECT id, name, parent_company_id, label, path::text FROM org.org_companies WHERE deleted_at IS NULL ORDER BY is_primary DESC, created_at ASC')->fetchAll(PDO::FETCH_ASSOC);
            if (count($companies) !== count($spec['initial_companies'])) {
                throw new RuntimeException('Seeded company count differs from the preset.');
            }
            $byName = array_column($companies, null, 'name');
            $companyPaths = [];
            foreach ($spec['initial_companies'] as $comp) {
                $row = $byName[$comp['name']] ?? throw new RuntimeException('Seeded company missing.');
                $parent = $comp['parent_code'];
                $expectedParent = $parent === null ? null : $companyMap[$parent];
                $expectedPath = $parent === null ? $row['label'] : $companyPaths[$parent].'.'.$row['label'];
                if ($row['parent_company_id'] !== $expectedParent || $row['path'] !== $expectedPath) {
                    throw new RuntimeException('Seeded company parent or path differs from the preset.');
                }
                $companyId = $companyMap[$comp['code']] = $row['id'];
                $companyPaths[$comp['code']] = $row['path'];
                $pdo->prepare("INSERT INTO org.org_settings (id, scope_level, company_id, setting_key, value_json, is_sensitive, updated_by, updated_at) VALUES (?::uuid, 'company', ?::uuid, 'sim.company_code', ?::jsonb, false, ?::uuid, clock_timestamp()) ON CONFLICT DO NOTHING")
                    ->execute([UuidV7::generate(), $companyId, json_encode(['code' => $comp['code']], JSON_THROW_ON_ERROR), $ownerId]);
            }
            $deptMap = $this->seedDepartments($pdo, $spec['departments'], $companyMap, $ownerId);
            foreach ($resolvedMembers as $member) {
                $this->insertTenantMember($pdo, $member, $companyMap, $deptMap);
            }
            $rows = $pdo->query('SELECT id, company_id, parent_id, label, path::text FROM org.org_departments WHERE deleted_at IS NULL')
                ->fetchAll(PDO::FETCH_ASSOC);
            if (count($rows) !== count($spec['departments'])) {
                throw new RuntimeException('Seeded department count differs from the preset.');
            }
            $byId = array_column($rows, null, 'id');
            foreach ($spec['departments'] as $department) {
                $row = $byId[$deptMap[$department['code']]];
                $parent = $department['parent_code'] === null ? null : $byId[$deptMap[$department['parent_code']]];
                $expectedPath = $parent === null ? $row['label'] : $parent['path'].'.'.$row['label'];
                if ($row['company_id'] !== $companyMap[$department['company_code']]
                    || $row['parent_id'] !== ($parent['id'] ?? null) || $row['path'] !== $expectedPath) {
                    throw new RuntimeException('Seeded department company, parent or path differs from the preset.');
                }
            }
            $count = $pdo->prepare('SELECT count(*) FROM org.org_department_members WHERE user_id = ?');
            foreach ($resolvedMembers as $member) {
                $count->execute([$member['identity_id']]);
                if ((int) $count->fetchColumn() !== 1 + count($member['extra_departments'] ?? [])) {
                    throw new RuntimeException('Seeded department memberships differ from the preset.');
                }
            }
        });

        return ['owner_identity_id' => $ownerId, 'company_ids' => $companyMap, 'department_ids' => $deptMap, 'member_ids' => $memberMap];
    }

    /** @param list<array<string, mixed>> $departments @param array<string, string> $companyMap @return array<string, string> */
    private function seedDepartments(PDO $pdo, array $departments, array $companyMap, string $ownerId): array
    {
        $roots = $deptMap = $paths = [];
        foreach ($pdo->query("SELECT id, company_id, path::text AS path FROM org.org_departments WHERE code = 'root' AND deleted_at IS NULL")->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $roots[(string) $row['company_id']] = ['id' => (string) $row['id'], 'path' => (string) $row['path']];
        }
        foreach ($departments as $dept) {
            $companyId = $companyMap[(string) $dept['company_code']];
            $parent = $dept['parent_code'];
            if ($parent === null && isset($roots[$companyId])) {
                $id = $roots[$companyId]['id'];
                $paths[(string) $dept['code']] = $roots[$companyId]['path'];
                $deptMap[(string) $dept['code']] = $id;
                $pdo->prepare('UPDATE org.org_departments SET name = ?, code = ?, sort_order = ? WHERE id = ?::uuid')->execute([$dept['name'], $dept['code'], (int) $dept['sort_order'], $id]);
                unset($roots[$companyId]);
                continue;
            }
            $id = UuidV7::generate();
            $label = 'd_'.str_replace('-', '', $id);
            $parentId = $parent !== null ? $deptMap[(string) $parent] : null;
            $path = $parent !== null ? $paths[(string) $parent].'.'.$label : $label;
            $pdo->prepare('INSERT INTO org.org_departments (id, company_id, parent_id, label, path, name, code, head_user_id, sort_order) VALUES (?::uuid, ?::uuid, ?::uuid, ?, ?::ext.ltree, ?, ?, ?::uuid, ?)')
                ->execute([$id, $companyId, $parentId, $label, $path, $dept['name'], $dept['code'], $ownerId, (int) $dept['sort_order']]);
            $deptMap[(string) $dept['code']] = $id;
            $paths[(string) $dept['code']] = $path;
        }

        return $deptMap;
    }

    /** @param list<array<string, mixed>> $sharedActors @param array<string, array<string, mixed>> $accountsByKey @return array<string, array<string, mixed>> */
    private function seedSharedActors(array $sharedActors, array $accountsByKey): array
    {
        $seeded = [];
        foreach ($sharedActors as $actor) {
            $identity = new IdentityDatabase();
            $events = new IdentityEvents();
            $identities = new IdentityService($identity, $events);
            [$local, $domain] = explode('@', $actor['email'], 2);
            $actor['email'] = $local.'+'.bin2hex(random_bytes(8)).'@'.$domain;
            $identityId = $identities->create($actor['email'], $actor['full_name'], $actor['phone'], null);
            $signer = self::simulationSigner();
            $invitations = new InvitationService($identity, $identities, $events, $signer);
            $memberships = [];

            foreach ($actor['memberships'] as $accountKey => $spec) {
                $acc = $accountsByKey[$accountKey];
                $accountId = $acc['account_id'];
                $companyId = $acc['company_ids'][$spec['company_code']];
                $deptId = $acc['department_ids'][$spec['department_code']];
                $member = ['identity_id' => $identityId, 'email' => $actor['email'],
                    'phone' => $actor['phone'], 'full_name' => $actor['full_name']] + $spec;
                $pdo = $this->openTenantMaintenancePdo($accountId);
                $seedMember = function () use ($pdo, $member, $acc, $identityId, $companyId, $spec): void {
                    $this->insertTenantMember($pdo, $member, $acc['company_ids'], $acc['department_ids']);
                    $pdo->prepare("INSERT INTO org.org_settings (id, scope_level, company_id, user_id, setting_key, value_json, is_sensitive, updated_by)
                        VALUES (?, 'user', ?, ?, 'sim.account_role', ?::jsonb, false, ?) ON CONFLICT DO NOTHING")
                        ->execute([UuidV7::generate(), $companyId, $identityId, json_encode(['role_code' => $spec['company_role']], JSON_THROW_ON_ERROR), $identityId]);
                };

                $invitationId = null;
                $roleId = UuidV7::generate();
                if (isset($spec['delivery_email'])) {
                    $invitationId = $this->inviteSharedActor($invitations, $signer, $pdo, $acc, $companyId, $deptId, $roleId, $member, $seedMember);
                } else {
                    $this->inTenantTx($pdo, $accountId, $identityId, $seedMember);
                    $this->ensureMembership($identityId, $accountId, $companyId);
                }
                $this->inTenantTx($pdo, $accountId, $identityId, static function () use ($pdo, $member): void {
                    $query = $pdo->prepare('SELECT id, email, phone FROM org.org_users WHERE id = ?');
                    $query->execute([$member['identity_id']]);
                    if ($query->fetch(PDO::FETCH_ASSOC) !== ['id' => $member['identity_id'], 'email' => $member['email'], 'phone' => $member['phone']]) {
                        throw new RuntimeException('Tenant profile differs from the shared global identity.');
                    }
                });
                $memberships[$accountKey] = ['account_id' => $accountId, 'db_name' => $acc['db_name'],
                    'company_id' => $companyId, 'department_id' => $deptId, 'company_role' => $spec['company_role'],
                    'role_id' => $roleId, 'invitation_id' => $invitationId, 'delivery_email' => $spec['delivery_email'] ?? null];
            }
            $seeded[$actor['key']] = ['identity_id' => $identityId, 'email' => $actor['email'],
                'phone' => $actor['phone'], 'memberships' => $memberships];
        }

        return $seeded;
    }

    private function inviteSharedActor(
        InvitationService $service, SignedIdentityTokens $signer, PDO $pdo, array $account,
        string $company, string $department, string $role, array $member, \Closure $seedMember,
    ): string {
        $accountId = $account['account_id'];
        $inviter = $account['owner_identity_id'];
        $deliveryEmail = $member['delivery_email'];
        if (strcasecmp($deliveryEmail, $member['email']) === 0) {
            throw new RuntimeException('The invitation delivery address must differ from the global identity email.');
        }
        $invitation = $service->issue($accountId, $company, $role, $inviter, $deliveryEmail, 900, $signer->prepare());
        $invitationId = $invitation['invitation_id'];
        $this->inTenantTx($pdo, $accountId, $inviter, static function () use ($pdo, $invitation, $company, $role, $department, $inviter, $deliveryEmail): void {
            $pdo->prepare("INSERT INTO org.org_invitations (id, company_id, delivery_email, token_hash, intended_role_id, department_id, invited_by_user_id, expires_at)
                VALUES (?, ?, ?, pg_catalog.decode(?, 'hex'), ?, ?, ?, ?)")
                ->execute([$invitation['invitation_id'], $company, $deliveryEmail, hash('sha256', $invitation['invitation_token']),
                    $role, $department, $inviter, $invitation['expires_at']]);
        });

        $accept = function (string $identityId) use ($pdo, $accountId, $invitationId, $company, $role, $seedMember): void {
            $this->inTenantTx($pdo, $accountId, $identityId, static function () use ($pdo, $identityId, $invitationId, $company, $role, $seedMember): void {
                $stmt = $pdo->prepare('SELECT status, accepted_by_identity_id, expires_at > pg_catalog.now() AS usable
                    FROM org.org_invitations WHERE id = ? AND company_id = ? AND intended_role_id = ? FOR UPDATE');
                $stmt->execute([$invitationId, $company, $role]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($row === false || ($row['status'] === 'accepted' && $row['accepted_by_identity_id'] !== $identityId)) {
                    throw new RuntimeException('Tenant invitation does not bind the authenticated identity.');
                }
                if ($row['status'] === 'accepted') {
                    return;
                }
                if ($row['status'] !== 'pending' || $row['usable'] !== true) {
                    throw new RuntimeException('Tenant invitation is no longer usable.');
                }
                $seedMember();
                $pdo->prepare("UPDATE org.org_invitations SET status = 'accepted', accepted_by_identity_id = ?, accepted_at = pg_catalog.now() WHERE id = ?")
                    ->execute([$identityId, $invitationId]);
            });
        };

        // The simulation handles the tenant side of the IdP's invitation port on the verified Beta database.
        $tenant = new class([$accountId, $company, $role, $invitationId, $member['identity_id']], $accept) implements TenantInvitationAcceptor {
            public function __construct(private readonly array $expected, private readonly \Closure $acceptance) {}

            public function accept(string $account, string $company, string $role, string $invitation, string $identity): void
            {
                if ([$account, $company, $role, $invitation, $identity] !== $this->expected) {
                    throw new RuntimeException('Invitation acceptance was routed to a different tenant or identity.');
                }
                ($this->acceptance)($identity);
            }
        };
        $receipt = $service->accept($member['identity_id'], $invitation['invitation_token'], $tenant, UuidV7::generate());
        if ($receipt !== ['account_id' => $accountId, 'company_id' => $company, 'org_user_id' => $member['identity_id']]) {
            throw new RuntimeException('Invitation acceptance did not link the expected identity.');
        }

        return $invitationId;
    }

    public static function simulationSigner(): SignedIdentityTokens
    {
        $keys = new class implements SigningKeys {
            private readonly string $seed;

            public function __construct()
            {
                $this->seed = random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES);
            }

            public function signingKey(): array
            {
                return ['kid' => 'provision-sim', 'key' => $this->seed];
            }

            public function publicKey(string $kid): ?string
            {
                return $kid === 'provision-sim' ? sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($this->seed)) : null;
            }
        };

        return new Ed25519TokenCodec($keys, new JcsCanonicalizer(), 'provision-sim');
    }

    /** @param array<string, mixed> $member @param array<string, string> $companyMap @param array<string, string> $deptMap */
    private function insertTenantMember(PDO $pdo, array $member, array $companyMap, array $deptMap): void
    {
        $userId = (string) $member['identity_id'];
        $companyId = $companyMap[(string) $member['company_code']];
        $pdo->prepare("INSERT INTO org.org_users (id, email, phone, full_name, locale, timezone, is_company_owner) VALUES (?::uuid, ?, ?, ?, 'ru-RU', 'Europe/Moscow', false) ON CONFLICT (id) DO NOTHING")
            ->execute([$userId, $member['email'], $member['phone'] ?? null, $member['full_name']]);
        foreach (array_values(array_unique(array_merge([$member['company_code']], $member['extra_companies'] ?? []))) as $idx => $code) {
            if (isset($companyMap[$code])) {
                $pdo->prepare('INSERT INTO org.org_company_members (company_id, user_id, is_default) VALUES (?::uuid, ?::uuid, ?::boolean) ON CONFLICT DO NOTHING')
                    ->execute([$companyMap[$code], $userId, $idx === 0 ? 'true' : 'false']);
            }
        }
        $insert = $pdo->prepare('INSERT INTO org.org_department_members (id, company_id, department_id, user_id, role, is_primary) VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?::boolean) ON CONFLICT DO NOTHING');
        foreach ([$member['department_code'], ...($member['extra_departments'] ?? [])] as $index => $code) {
            $insert->execute([UuidV7::generate(), $companyId, $deptMap[$code], $userId,
                $index === 0 ? $member['dept_role'] : 'member', $index === 0 ? 'true' : 'false']);
        }
    }

    private function inTenantTx(PDO $pdo, string $accountId, string $actorId, callable $fn): void
    {
        $pdo->beginTransaction();
        try {
            $pdo->prepare("SELECT pg_catalog.set_config('flexcrm.account_id', ?, true), pg_catalog.set_config('flexcrm.company_id', '', true), pg_catalog.set_config('flexcrm.actor_id', ?, true), pg_catalog.set_config('flexcrm.company_mode', 'system', true), pg_catalog.set_config('flexcrm.visible_company_ids', '{}', true)")->execute([$accountId, $actorId]);
            $fn();
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private function ensureMembership(string $identityId, string $accountId, ?string $lastCompanyId = null): void
    {
        $this->cpDb->table('identity.cp_identity_accounts')->upsert([['identity_id' => $identityId, 'account_id' => $accountId, 'membership_status' => 'active', 'account_revocation_epoch' => 1, 'last_company_id' => $lastCompanyId, 'joined_at' => now()]], ['identity_id', 'account_id'], ['membership_status', 'last_company_id']);
    }

    private function openTenantMaintenancePdo(string $accountId): PDO
    {
        $account = ProvisionSimTeardown::account($this->cpDb, $accountId);
        $cloner = $this->app->make(TenantDatabaseCloner::class);
        ProvisionSimTeardown::assertPhysicalCluster($cloner, $cloner->management($account->cluster_id), $account);
        $pdo = $cloner->tenant($account, 'maintenance');
        if ($pdo->query('SELECT current_user')->fetchColumn() !== 'crm_core_maintenance'
            || PostCloneVerifier::readMarker($pdo)
                !== PostCloneVerifier::expected($account)) {
            throw new RuntimeException('Topology seeding requires a verified tenant maintenance connection.');
        }

        return $pdo;
    }

    private function registerCleanupHandlers(): void
    {
        if ($this->cleanupRegistered) {
            return;
        }
        $this->cleanupRegistered = true;
        register_shutdown_function(function (): void {
            if (!$this->completed) {
                $this->rollbackTracked();
            }
        });
        if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            $handler = function (int $signal): void {
                $this->rollbackTracked();
                exit(128 + $signal);
            };
            pcntl_signal(SIGINT, $handler);
            pcntl_signal(SIGTERM, $handler);
        }
    }

    private function rollbackTracked(): void
    {
        while ($entry = array_pop($this->tracked)) {
            try {
                ProvisionSimTeardown::dropAccount($this->app, $this->cpDb, $this->guardConfig, $entry['account_id'], $entry['db_name']);
            } catch (Throwable $failure) {
                error_log('Simulation rollback failed: '.$failure->getMessage());
            }
        }
    }
}
