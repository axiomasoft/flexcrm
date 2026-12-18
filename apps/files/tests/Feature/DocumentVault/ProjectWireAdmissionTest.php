<?php

declare(strict_types=1);

namespace FlexCrm\Tests\OfficeFiles\Feature\DocumentVault;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Tenancy\CellHttpTenantAdmission;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Testing\TestGuardConfig;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\NonceReplayStoreInterface;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireResponse;
use FlexCrm\Modules\DocumentVault\Application\Actions\EnsureEntityDriveAction;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\Routing;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Enums\ContextKind;
use Vaulter\Drive\Models\Content\ScanPolicyState;
use Vaulter\Drive\Profiles\ProfilePolicy;
use Vaulter\Drive\Profiles\ProfileRegistry;

require_once __DIR__.'/WorkspaceDriveIsolationTest.php';

abstract class ProjectFilesCase extends WorkspaceDriveCase
{
    protected const string ENSURE = '/internal/v1/files/drives/ensure-entity-drive';
    protected const string FENCE = '/internal/v1/files/projects/fence';
    protected string $project;
    protected string $operation;
    protected string $key;
    protected array $versions;
    private string $tariffDirectory;
    private string $tariffKey;

    protected function seedProject(): void
    {
        $this->project = UuidV7::generate();
        $this->operation = UuidV7::generate();
        $this->key = UuidV7::generate();
        // Issue a real active-role session via the CRM admission kernel in the guarded clone.
        self::assertSame(200, $this->getPage()->getStatusCode());
        $session = $this->admin->table('access.active_role_sessions')->where('principal_id', $this->actor)
            ->where('company_id', $this->company)->where('active_role_id', $this->role)->first();
        self::assertNotNull($session);
        $fence = $this->admin->table('access.epoch_fence')->where('principal_type', 'user')
            ->where('principal_id', $this->actor)->where('company_id', $this->company)->first();
        $this->versions = [
            'role_revision' => $session->bound_role_revision, 'access_epoch' => $fence->access_epoch,
            'org_epoch' => $fence->org_scope_epoch, 'policy_epoch' => $this->admin->table('org.entitlement_cache')->value('policy_epoch'),
        ];
        $config = $this->app['config'];
        TestGuardConfig::forPrefix('flexcrm')->assertEnvironmentAndHost($config->get('database.redis.central.host'));
        $prefix = 'files-owner-'.bin2hex(random_bytes(12));
        $config->set('database.redis.central.prefix', $prefix.':');
        self::assertSame($prefix.':', $this->app['redis']->connection('central')->client()->getOption(\Redis::OPT_PREFIX));
        $this->tariffDirectory = sys_get_temp_dir().'/'.$prefix;
        mkdir($this->tariffDirectory, 0700);
        $config->set('files.entitlement_key_directory', $this->tariffDirectory);
        $pair = sodium_crypto_sign_keypair();
        $this->tariffKey = sodium_crypto_sign_secretkey($pair);
        file_put_contents($this->tariffDirectory.'/keys.json', json_encode(['keys' => ['owner' => [
            'status' => 'active', 'public_key' => base64_encode(sodium_crypto_sign_publickey($pair)),
        ]]], JSON_THROW_ON_ERROR));
        sodium_memzero($pair);
        $this->publishTariff(true);
    }

    protected function publishTariff(bool $enabled, ?int $epoch = null, bool $expired = false, bool $invalid = false): void
    {
        $account = $this->fixture['binding']['account_id'];
        $epoch ??= $this->versions['policy_epoch'];
        $issued = time() - ($expired ? 301 : 0);
        $snapshot = [
            'schema_version' => 1, 'account_id' => $account, 'policy_epoch' => $epoch,
            'key_id' => 'owner', 'signing_alg' => 'Ed25519',
            'features' => ['files.core.enabled' => $enabled], 'limits' => (object) [],
            'issued_at' => date(DATE_ATOM, $issued), 'expires_at' => date(DATE_ATOM, $issued + 300),
        ];
        $jcs = new JcsCanonicalizer();
        $signature = sodium_crypto_sign_detached('flexcrm:entitlement_snapshot:v1:'.$jcs->canonicalizeValue($snapshot), $this->tariffKey);
        $snapshot['signature_ed25519'] = base64_encode($invalid ? ~$signature : $signature);
        $redis = $this->app['redis']->connection('central');
        $redis->setex('ent:snap:v1:'.$account, 300, $jcs->canonicalizeValue($snapshot));
        $redis->setex('ent:epoch:v1:'.$account, 300, (string) $epoch);
    }

    protected function tearDown(): void
    {
        if (isset($this->tariffKey)) {
            sodium_memzero($this->tariffKey);
            unlink($this->tariffDirectory.'/keys.json');
            rmdir($this->tariffDirectory);
        }
        parent::tearDown();
    }

    protected function signed(array $data = [], string $path = self::ENSURE, string $caller = 'crm', string $audience = 'files'): array
    {
        $sender = new WireProtocol(new WireHeaderConfig(
            'FlexCrm', $caller, ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central',
            signatureSuffix: 'Context-Sig', scopeIdClaim: 'company_id', scopeModeClaim: 'company_mode',
        ), new MountedWireKeys(new FileSecrets($this->fixture['mount'])), nonceStore: new class implements NonceReplayStoreInterface {
            private array $seen = [];

            public function claimOnce(string $namespace, string $nonce, int $ttlMs): bool
            {
                if (isset($this->seen[$namespace][$nonce])) {
                    return false;
                }

                return $this->seen[$namespace][$nonce] = true;
            }
        });
        $operation = new WireOperation($path === self::ENSURE ? 'files.drives.ensure_entity_drive' : 'files.projects.fence', 'POST', $path);
        $context = WireContext::fromClaims($this->versions + [
            'account_id' => $this->fixture['binding']['account_id'], 'incarnation' => $this->fixture['binding']['incarnation'],
            'company_id' => $this->company, 'company_mode' => 'scoped', 'actor_id' => $this->actor,
            'active_role_id' => $this->role, 'active_role_slug' => 'company_admin',
            'issuer_cell' => $caller, 'audience_cell' => $audience,
            'issued_at_unix_ms' => (int) (microtime(true) * 1000), 'nonce' => bin2hex(random_bytes(16)), 'hop_count' => 0,
        ], $sender->headers);
        $body = $path === self::ENSURE ? $data + [
            'profile' => 'crm_entity', 'entity_type' => 'projects.project', 'entity_id' => $this->project,
            'seed_folders' => ['Документы'],
        ] : $data;
        $wire = $sender->request($operation, $context, $this->operation, $this->key, json_encode($body, JSON_THROW_ON_ERROR),
            5000, '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01');
        $request = Request::create('https://files.local'.$path, 'POST', content: $wire->body);
        $request->headers->add($wire->headers);

        return [$sender, $wire, $request];
    }

    protected function ensure(
        array $data = [], int $status = 200, ?bool $replayed = null, ?string $errorCode = null,
    ): ?object {
        [$sender, $wire, $request] = $this->signed($data);
        $response = $this->app->make(Kernel::class)->handle($request);
        self::assertSame($status, $response->getStatusCode(), (string) $response->getContent());
        $receipt = $sender->verifyResponse($wire, 'files', new WireResponse(
            $response->getStatusCode(), $response->headers->all(), (string) $response->getContent(),
        ));
        self::assertSame($status, $receipt->result->status);
        self::assertSame($status === 200 ? WireOutcome::Applied : WireOutcome::NotApplied, $receipt->result->outcome);
        if ($replayed !== null) {
            self::assertSame($replayed, $receipt->replayed);
        }
        if ($errorCode !== null) {
            self::assertSame($errorCode, $receipt->result->problem?->error_code);
        }
        self::assertSame(ContextKind::Missing, $this->app->make(TenantRuntime::class)->current()->kind);
        self::assertFalse($request->attributes->has(CellHttpTenantAdmission::SELECTION_ATTRIBUTE));
        self::assertSame(0, $this->app['db']->connection('pgsql')->transactionLevel());

        return $receipt->result->data;
    }
}

final class ProjectWireAdmissionTest extends ProjectFilesCase
{
    public function testSignedEnsureActivatesScanPoliciesOnlyForNewCompanyAndProjectDrives(): void
    {
        $this->withWorkspace(function (): void {
            $this->seedProject();
            $profiles = $this->app->make(ProfileRegistry::class);
            $policy = $this->app->make(ProfilePolicy::class);
            foreach ([
                'company' => ['profile' => 'company_drive', 'entity_type' => 'org.company', 'entity_id' => $this->company],
                'crm-entity' => ['profile' => 'crm_entity', 'entity_type' => 'projects.project', 'entity_id' => $this->project],
            ] as $profile => $input) {
                $this->key = UuidV7::generate();
                $this->operation = UuidV7::generate();
                $result = $this->ensure($input, replayed: false);
                $snapshot = function () use ($result): array {
                    $rows = fn (string $table): array => $this->admin->table('files.'.$table)
                        ->where('tenant_id', $this->company)->where('drive_id', $result->drive_id)
                        ->selectRaw('*, xmin::text AS write_version')->orderBy('id')->get()->all();

                    return [$rows('v_scan_policy_states'), $rows('v_scan_backfill_runs')];
                };
                [$states, $runs] = $snapshot();
                self::assertCount(2, $states);
                $indexed = array_column($states, null, 'predicate_key');
                self::assertEqualsCanonicalizing(['global', 'profile:'.$profile], array_keys($indexed));
                $specKeys = [];
                foreach ($policy->scanSpecs($profiles->get($profile)) as $spec) {
                    $state = $indexed[$spec->predicateKey];
                    self::assertSame($spec->configFingerprint(), $state->config_fingerprint);
                    self::assertSame($spec->mode->value, $state->mode);
                    self::assertSame($spec->specKey(), $state->spec_key);
                    $specKeys[] = $spec->specKey();
                }
                self::assertEqualsCanonicalizing(array_values(array_unique($specKeys)), array_column($runs, 'spec_key'));
                self::assertEquals($result, $this->ensure($input, replayed: true));
                self::assertEquals([$states, $runs], $snapshot());
                $this->key = UuidV7::generate();
                $this->operation = UuidV7::generate();
                self::assertEquals($result, $this->ensure($input, replayed: false));
                self::assertEquals([$states, $runs], $snapshot());
            }
        });
    }

    public function testFailedProfileActivationRollsBackTheDriveAndGlobalPolicy(): void
    {
        $this->withWorkspace(function (): void {
            $this->seedProject();
            $counts = fn (): array => array_map(fn (string $table): int => $this->admin->table('files.'.$table)->count(),
                ['v_drives', 'v_nodes', 'v_node_grants', 'v_scan_policy_states', 'v_scan_backfill_runs', 'files_wire_commands']);
            $before = $counts();
            $rejected = false;
            $this->app['events']->listen('eloquent.created: '.ScanPolicyState::class, static function (ScanPolicyState $state) use (&$rejected): void {
                if ($state->predicate_key === 'profile:crm-entity') {
                    $rejected = true;
                    throw new WireError('test_scan_activation_failed', 503, 'Profile scan activation failed.');
                }
            });
            self::assertNull($this->ensure(status: 503, replayed: false));
            self::assertTrue($rejected);
            self::assertSame($before, $counts());
        });
    }

    public function testCurrentSignedFilesTariffGatesBothFirstWriteAndReplay(): void
    {
        $this->withWorkspace(function (): void {
            $this->seedProject();
            $counts = fn (): array => array_map(fn (string $table): int => $this->admin->table('files.'.$table)->count(),
                ['v_drives', 'v_nodes', 'v_node_grants', 'files_wire_commands']);
            $before = $counts();
            $this->publishTariff(false);
            self::assertNull($this->ensure(status: 503));
            $this->publishTariff(true, invalid: true);
            self::assertNull($this->ensure(status: 503));
            $this->publishTariff(true, expired: true);
            self::assertNull($this->ensure(status: 503));
            $this->publishTariff(true, $this->versions['policy_epoch'] + 1);
            self::assertNull($this->ensure(status: 403));
            self::assertSame($before, $counts());

            $this->publishTariff(true);
            $drive = $this->ensure(replayed: false);
            self::assertEquals($drive, $this->ensure(replayed: true));
            $applied = $counts();
            $redis = $this->app['redis']->connection('central');
            $kill = 'ent:kill:v1:'.$this->fixture['binding']['account_id'].':files.core.enabled';
            $redis->setex($kill, 300, '1');
            self::assertNull($this->ensure(status: 503, replayed: false));
            $redis->del($kill);
            $epoch = $this->versions['policy_epoch'];
            $this->publishTariff(true, $epoch + 1);
            self::assertNull($this->ensure(status: 403, replayed: false, errorCode: 'files_entitlement_denied'));
            self::assertSame($applied, $counts());
            $this->versions['policy_epoch'] = $epoch + 2;
            self::assertNull($this->ensure(status: 503, replayed: false, errorCode: 'files_entitlement_unavailable'));
            self::assertSame($applied, $counts());
            $this->versions['policy_epoch'] = $epoch;
            $this->publishTariff(false, $this->versions['policy_epoch'] + 1);
            self::assertNull($this->ensure(status: 503, replayed: false));
            ++$this->versions['policy_epoch'];
            self::assertNull($this->ensure(status: 503, replayed: false));
            $this->key = UuidV7::generate();
            $this->operation = UuidV7::generate();
            self::assertNull($this->ensure(['entity_id' => UuidV7::generate()], 503));
            self::assertSame($applied, $counts());
        });
    }

    public function testSignedEnsureVerifiesAudienceBeforeSelectionAndReusesTheOnlyRoot(): void
    {
        $this->withWorkspace(function (): void {
            $this->seedProject();
            $routes = 0;
            $this->app['events']->listen(Routing::class, static function () use (&$routes): void {
                ++$routes;
            });
            foreach ([['crm', 'feed'], ['files', 'files']] as [$caller, $audience]) {
                [, , $request] = $this->signed(caller: $caller, audience: $audience);
                $response = $this->app->make(Kernel::class)->handle($request);
                self::assertSame(403, $response->getStatusCode());
                self::assertSame(0, $routes);
                self::assertFalse($request->attributes->has(CellHttpTenantAdmission::SELECTION_ATTRIBUTE));
                self::assertSame(ContextKind::Missing, $this->app->make(TenantRuntime::class)->current()->kind);
            }
            self::assertFalse($this->admin->table('files.v_drives')->where('owner_id', $this->project)->exists());
            $result = $this->ensure();
            $seed = implode(':', [$this->fixture['binding']['account_id'], $this->company, 'entity_drive', 'projects.project', $this->project]);
            self::assertSame(EnsureEntityDriveAction::uuidV5(EnsureEntityDriveAction::DRIVE_NS, $seed), $result->drive_id);
            self::assertSame(EnsureEntityDriveAction::uuidV5(EnsureEntityDriveAction::ROOT_NS, $seed), $result->root_node_id);
            self::assertEquals($result, $this->ensure());
            $this->ensure(['seed_folders' => ['Другие']], 409);
            $this->key = UuidV7::generate();
            $this->operation = UuidV7::generate();
            self::assertEquals($result, $this->ensure());
            self::assertSame(1, $this->admin->table('files.v_drives')->where('owner_id', $this->project)->count());
            self::assertSame(2, $this->admin->table('files.v_nodes')->where('drive_id', $result->drive_id)->count());
            self::assertSame(1, $this->admin->table('files.v_nodes')->where('drive_id', $result->drive_id)->whereNull('parent_id')->count());
            $this->admin->table('files.ref_org_users')->where('company_id', $this->company)->where('id', $this->actor)->update(['is_active' => false]);
            $this->ensure(status: 403);
        });
    }
}
