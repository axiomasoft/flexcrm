<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\Tenancy;

use App\Tenancy\FilesDriveAdmission;
use DateTimeImmutable;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Http\ContextRequestBoundaryMiddleware;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Signing\WireSignatureVerifier;
use FlexChassis\Wire\Signing\WireSigner;
use FlexCrm\Modules\Access\Application\Services\SignedTariffGate;
use FlexCrm\Modules\Access\Infrastructure\Cache\RedisEntitlementSeatCache;
use FlexCrm\Modules\Entitlements\Application\Services\Ed25519SnapshotSigner as SeatSigner;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\Ed25519SnapshotSigner;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\VerticalRegistry;
use FlexCrm\Modules\VerticalHost\Infrastructure\Packman\CompiledVerticalRegistry;
use FlexCrm\Tests\CrmCore\Feature\OrgStructure\OrgHttpPostgresTestCase;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Enums\ContextKind;

require_once dirname(__DIR__).'/OrgStructure/OrgRestApiTest.php';

final class FilesDriveAdmissionTest extends OrgHttpPostgresTestCase
{
    private string $keys;
    private string $token;
    private bool $uploadAuthoritiesPublished = false;
    private mixed $quotaProcess = null;
    private array $quotaPipes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(VerticalRegistry::class, new CompiledVerticalRegistry());
        $this->keys = sys_get_temp_dir().'/drive-admission-'.bin2hex(random_bytes(8));
        mkdir($this->keys, 0700);
        foreach (['crm', 'files', 'messenger'] as $cell) {
            file_put_contents($this->keys.'/'.$cell.'.json', json_encode([
                'active' => 'v1', 'keys' => ['v1' => base64_encode(random_bytes(32))],
            ], JSON_THROW_ON_ERROR));
        }
        $this->app['config']->set([
            'auth_idp.verification_key_directory' => $this->keys,
            'org_structure.wire_key_directory' => $this->keys,
        ]);
        $this->admin->statement('GRANT CONNECT ON DATABASE "'.$this->database.'" TO office_files_runtime');
        $this->admin->table('access.role_permissions')->insert([
            'account_id' => self::ACCOUNT, 'role_id' => self::ROLE, 'module_key' => 'files', 'entity_key' => 'objects',
            'action' => 'read', 'permission_key' => 'files.objects.read', 'data_scope' => 'company', 'effect' => 'allow',
            'field_policy_json' => json_encode(['default_mode' => 'hidden', 'fields' => array_fill_keys(
                ['id', 'name', 'profile', 'status'], ['mode' => 'read_only'],
            )], JSON_THROW_ON_ERROR),
        ]);

        $this->token = $this->assertion(1);
    }

    private function assertion(int|string|null $policyEpoch): string
    {
        $pair = sodium_crypto_sign_keypair();
        file_put_contents($this->keys.'/verification.json', json_encode([
            'keys' => ['idp' => base64_encode(sodium_crypto_sign_publickey($pair))],
        ], JSON_THROW_ON_ERROR));
        $encode = static fn (string $bytes): string => sodium_bin2base64($bytes, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        $jcs = new JcsCanonicalizer();
        $data = $encode($jcs->canonicalizeValue(['alg' => 'EdDSA', 'kid' => 'idp', 'typ' => 'account-access+jwt'])).'.'
            .$encode($jcs->canonicalizeValue([
                'iss' => $this->app['config']->get('auth_idp.issuer'), 'aud' => self::ACCOUNT,
                'sub' => $this->member, 'jti' => UuidV7::generate(), 'iat' => time(), 'exp' => time() + 45,
                'rev_epoch' => 1, 'acc_rev_epoch' => 1,
            ] + ($policyEpoch === null ? [] : ['pol_epoch' => $policyEpoch])));
        $signature = sodium_crypto_sign_detached($data, sodium_crypto_sign_secretkey($pair));
        sodium_memzero($pair);

        return $data.'.'.$encode($signature);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->keys.'/*') as $file) {
            unlink($file);
        }
        rmdir($this->keys);
        parent::tearDown();
    }

    private function challenge(array $changes = []): string
    {
        $query = hash('sha256', 'per_page=1');
        $issued = (int) (microtime(true) * 1000);

        return (new JcsCanonicalizer())->canonicalizeValue($changes + [
            'issuer' => 'files', 'audience' => 'crm', 'nonce' => bin2hex(random_bytes(32)),
            'issued_ms' => $issued, 'expires_ms' => $issued + 3000, 'credential_sha256' => hash('sha256', $this->token),
            'account_id' => self::ACCOUNT, 'resource_ref' => self::RESOURCE, 'incarnation' => self::INCARNATION,
            'recovery_generation' => self::GENERATION, 'company_id' => self::COMPANY, 'role_id' => self::ROLE,
            'method' => 'GET', 'path' => '/api/v1/drives', 'query_sha256' => $query,
            'request_sha256' => hash('sha256', "GET\n/api/v1/drives\n".$query),
        ]);
    }

    private function sendChallenge(string $body, ?string $original = null, string $method = 'POST'): Response
    {
        $kernel = $this->app->make(Kernel::class);
        $keys = new MountedWireKeys(new FileSecrets($this->keys));
        $request = Request::create('https://localhost'.FilesDriveAdmission::PATH, $method, server: [
            'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->token,
            'HTTP_FLEXCRM_ADMISSION_SIG' => (new WireSigner($keys))->sign('files', "flexcrm:files-drive:challenge:v1\n".($original ?? $body)),
        ], content: $body);
        $response = $kernel->handle($request);
        self::assertSame(ContextKind::Missing, $this->app->make(TenantRuntime::class)->current()->kind);

        return $response;
    }

    public function testSignedPolicyEpochMustMatchTheCurrentVerifiedPlan(): void
    {
        $cache = $this->admin->table('org.entitlement_cache')->where('id', 1);
        self::assertSame(1, (int) $cache->value('policy_epoch'));
        foreach ([2, null, '1', 0] as $epoch) {
            $this->token = $this->assertion($epoch);
            self::assertSame(403, $this->sendChallenge($this->challenge())->getStatusCode());
        }
        $this->token = $this->assertion(1);
        self::assertSame(200, $this->sendChallenge($this->challenge())->getStatusCode());

        // Publish a correctly signed second snapshot so a stale JWT is the only mismatch.
        $pair = sodium_crypto_sign_keypair();
        $keyId = 'files-policy-test';
        file_put_contents($this->app['config']->get('org_structure.entitlement_public_keys').'/keys.json', json_encode([
            'keys' => [$keyId => ['status' => 'active', 'public_key' => base64_encode(sodium_crypto_sign_publickey($pair))]],
        ], JSON_THROW_ON_ERROR));
        $fields = (new Ed25519SnapshotSigner(new JcsCanonicalizer()))->sign(
            self::ACCOUNT, 2, new DateTimeImmutable(), $this->entitlementPolicy(), $keyId, sodium_crypto_sign_secretkey($pair),
        )->provisioningFields();
        sodium_memzero($pair);
        $cache->update([
            'policy_epoch' => 2, 'key_id' => $fields['key_id'], 'payload_jcs' => $fields['payload'],
            'payload_json' => $fields['payload'], 'ed25519_sig' => $fields['signature'],
            'issued_at' => $fields['issued_at'], 'expires_at' => $fields['expires_at'], 'stale_until' => $fields['stale_until'],
        ]);
        self::assertSame(403, $this->sendChallenge($this->challenge())->getStatusCode());
        $this->token = $this->assertion(2);
        self::assertSame(200, $this->sendChallenge($this->challenge())->getStatusCode());
    }

    private function refreshFixtureRole(): void
    {
        $revision = $this->admin->table('access.roles')->where('id', self::ROLE)->value('role_revision');
        $this->admin->table('access.active_role_sessions')->where('active_role_id', self::ROLE)
            ->where('principal_id', $this->member)->where('company_id', self::COMPANY)->whereNull('invalidated_at')
            ->update(['bound_role_revision' => $revision, 'session_epoch' => $this->admin->raw('session_epoch + 1')]);
    }

    public function testNewSurfaceRequiresExactProofAndCompleteFieldAuthority(): void
    {
        $path = '/api/v1/files/drive-page';
        $query = hash('sha256', 'driveId='.UuidV7::generate());
        $fields = ['path' => $path, 'query_sha256' => $query,
            'request_sha256' => hash('sha256', "GET\n".$path."\n".$query)];
        self::assertSame(403, $this->sendChallenge($this->challenge($fields))->getStatusCode());
        $this->admin->table('access.role_permissions')->where('role_id', self::ROLE)
            ->where('permission_key', 'files.objects.read')->update([
                'field_policy_json' => json_encode(['default_mode' => 'read_only'], JSON_THROW_ON_ERROR),
            ]);
        // Refresh only the synthetic role after directly changing its fixture grant.
        $this->refreshFixtureRole();
        $response = $this->sendChallenge($this->challenge($fields));
        self::assertSame(200, $response->getStatusCode());
        $proof = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('office_files.company_drive.read', $proof['capability']);
        self::assertSame(max($proof['versions']['org_scope_epoch'], $proof['versions']['hierarchy_epoch']), $proof['versions']['org_epoch']);
        self::assertIsString($proof['versions']['role_slug']);
        self::assertSame(403, $this->sendChallenge($this->challenge(['path' => '/api/vaulter/v1/nodes/'.UuidV7::generate()] + $fields))->getStatusCode());
        $path = '/api/v1/files/uploads/tus';
        $query = hash('sha256', '');
        $content = hash('sha256', '{}');
        $headers = hash('sha256', 'test-headers');
        self::assertSame(403, $this->sendChallenge($this->challenge([
            'method' => 'POST', 'path' => $path, 'query_sha256' => $query, 'content_sha256' => $content,
            'headers_sha256' => $headers,
            'request_sha256' => hash('sha256', "POST\n".$path."\n".$query."\n".$content."\n".$headers),
        ]))->getStatusCode());
    }

    public function testOwnerPresetFieldsAndCreatePreviewStayBoundToExactRead(): void
    {
        $catalog = json_decode(file_get_contents(dirname(__DIR__, 5).'/architecture/manifests/access-catalog.json'), true, flags: JSON_THROW_ON_ERROR);
        $owner = $catalog['presets']['system.account_owner']['grants'];
        $readPolicy = $owner['files.objects.read']['field_policy'];
        $writePolicy = $owner['files.objects.write']['field_policy'];
        $read = $this->admin->table('access.role_permissions')->where('role_id', self::ROLE)->where('permission_key', 'files.objects.read');
        $encode = static fn (array $policy): string => json_encode($policy, JSON_THROW_ON_ERROR);
        $read->update(['field_policy_json' => $encode($readPolicy), 'fls_overrides' => $encode($readPolicy)]);
        $this->refreshFixtureRole();
        $node = UuidV7::generate();
        $challenge = function (string $path, string $method = 'GET', ?array $sections = null): string {
            $query = hash('sha256', '');
            $fields = ['method' => $method, 'path' => $path, 'query_sha256' => $query];
            if ($sections !== null) {
                $fields['inspector_sections'] = $sections;
            }
            if ($method !== 'GET') {
                $fields += ['content_sha256' => hash('sha256', '{}'), 'headers_sha256' => hash('sha256', 'headers')];
            }
            $fields['request_sha256'] = hash('sha256', $method."\n".$path."\n".$query
                .($method === 'GET' ? '' : "\n".$fields['content_sha256']."\n".$fields['headers_sha256']));

            return $this->challenge($fields);
        };
        $proof = function (string $path) use ($challenge): array {
            $response = $this->sendChallenge($challenge($path));
            self::assertSame(200, $response->getStatusCode());
            (new WireSignatureVerifier(new MountedWireKeys(new FileSecrets($this->keys))))->verify(
                'crm', $response->headers->get('FlexCrm-Admission-Sig'), "flexcrm:files-drive:proof:v1\n".$response->getContent(),
            );

            return json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        };
        $resolve = '/api/v1/files/nodes/'.$node.'/resolve-pointer';
        $selection = $challenge($resolve, 'POST');
        $admitted = $this->sendChallenge($selection);
        self::assertSame(200, $admitted->getStatusCode());
        self::assertSame('office_files.company_drive.read', json_decode($admitted->getContent(), true, flags: JSON_THROW_ON_ERROR)['capability']);
        self::assertSame(403, $this->sendChallenge($challenge($resolve, 'GET'))->getStatusCode());
        self::assertSame(403, $this->sendChallenge($challenge($resolve, 'POST'), $selection)->getStatusCode());
        $path = '/api/vaulter/v1/nodes/'.$node;
        self::assertFalse($proof($path)['can_create']);
        self::assertFalse($proof('/api/v1/files/recent')['create_projection']);
        $this->admin->table('access.role_permissions')->insert([
            'account_id' => self::ACCOUNT, 'role_id' => self::ROLE, 'module_key' => 'files', 'entity_key' => 'objects',
            'action' => 'write', 'permission_key' => 'files.objects.write', 'data_scope' => 'company', 'effect' => 'allow',
            'field_policy_json' => $encode($writePolicy), 'fls_overrides' => $encode($writePolicy),
        ]);
        $write = $this->admin->table('access.role_permissions')->where('role_id', self::ROLE)->where('permission_key', 'files.objects.write');
        $this->refreshFixtureRole();
        $current = $proof($path);
        self::assertSame('office_files.company_drive.read', $current['capability']);
        self::assertTrue($current['can_create']);
        self::assertArrayNotHasKey('create_projection', $current);
        foreach (['/api/v1/drives', '/api/vaulter/v1/files/'.$node.'/download'] as $other) {
            $otherProof = $proof($other);
            self::assertArrayNotHasKey('can_create', $otherProof);
            self::assertArrayNotHasKey('create_projection', $otherProof);
        }
        foreach (['/api/v1/files/drive-page', '/api/v1/files/recent', $path.'/abilities',
            '/api/vaulter/v1/drives/'.$node.'/nodes', '/api/vaulter/v1/drives/'.$node.'/search',
            '/api/vaulter/v1/drives/'.$node.'/starred', '/api/vaulter/v1/drives/'.$node.'/trash'] as $projection) {
            $projectionProof = $proof($projection);
            self::assertTrue($projectionProof['create_projection']);
            self::assertArrayNotHasKey('can_create', $projectionProof);
        }
        $mutation = $this->sendChallenge($challenge($path, 'PATCH'));
        self::assertSame(200, $mutation->getStatusCode());
        $mutationProof = json_decode($mutation->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('office_files.company_drive.write', $mutationProof['capability']);
        self::assertArrayNotHasKey('can_create', $mutationProof);
        self::assertTrue($mutationProof['create_projection']);
        $inspector = $this->sendChallenge($challenge('/api/v1/files/nodes/'.$node.'/inspector', sections: ['properties']));
        self::assertSame(200, $inspector->getStatusCode());
        self::assertTrue(json_decode($inspector->getContent(), true, flags: JSON_THROW_ON_ERROR)['create_projection']);
        // Write grants alone cannot yield write hints without verified custody of an active seat.
        self::assertSame(['properties', 'access', 'activity', 'preview', 'grants', 'shares', 'revisions'],
            json_decode($inspector->getContent(), true, flags: JSON_THROW_ON_ERROR)['inspector_hints']);
        $write->update(['fls_overrides' => $encode($readPolicy)]);
        $this->refreshFixtureRole();
        self::assertFalse($proof($path)['can_create']);
        self::assertFalse($proof('/api/v1/files/recent')['create_projection']);
        self::assertSame(403, $this->sendChallenge($challenge($path, 'PATCH'))->getStatusCode());
        $partial = $readPolicy;
        array_pop($partial['patterns']);
        $read->update(['fls_overrides' => $encode($partial)]);
        $this->refreshFixtureRole();
        self::assertSame(403, $this->sendChallenge($challenge($path))->getStatusCode());
        self::assertArrayNotHasKey('can_create', $proof('/api/v1/drives'));
        $read->update(['fls_overrides' => $encode($readPolicy + ['explicit_deny' => ['properties.private']])]);
        $this->refreshFixtureRole();
        self::assertSame(403, $this->sendChallenge($challenge($path))->getStatusCode());
        $read->update(['field_policy_json' => '{}', 'fls_overrides' => '{}']);
        $this->refreshFixtureRole();
        self::assertSame(403, $this->sendChallenge($challenge('/api/v1/drives'))->getStatusCode());
    }

    public function testExtendedReadsRequireExplicitFieldsAndExactSignedProjection(): void
    {
        $catalog = json_decode(file_get_contents(dirname(__DIR__, 5).'/architecture/manifests/access-catalog.json'), true, flags: JSON_THROW_ON_ERROR);
        $policy = $catalog['presets']['system.account_owner']['grants']['files.objects.read']['field_policy'];
        $read = $this->admin->table('access.role_permissions')->where('role_id', self::ROLE)->where('permission_key', 'files.objects.read');
        $read->update(['field_policy_json' => json_encode($policy, JSON_THROW_ON_ERROR)]);
        $this->refreshFixtureRole();
        $node = UuidV7::generate();
        $revision = UuidV7::generate();
        $inspector = '/api/v1/files/nodes/'.$node.'/inspector';
        $historical = '/api/vaulter/v1/files/'.$node.'/revisions/'.$revision.'/download';
        $abilities = '/api/vaulter/v1/nodes/'.$node.'/abilities';
        $challenge = function (string $path, ?array $sections = null, string $rawQuery = ''): string {
            $query = hash('sha256', $rawQuery);
            $fields = ['method' => 'GET', 'path' => $path, 'query_sha256' => $query,
                'request_sha256' => hash('sha256', "GET\n".$path."\n".$query)];
            if ($sections !== null) {
                $fields['inspector_sections'] = $sections;
            }

            return $this->challenge($fields);
        };
        foreach ([[$historical, null], [$abilities, null], [$inspector, ['properties', 'access']]] as [$path, $sections]) {
            $response = $this->sendChallenge($challenge($path, $sections));
            self::assertSame(200, $response->getStatusCode());
            $proof = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('office_files.company_drive.read', $proof['capability']);
            self::assertArrayNotHasKey('can_create', $proof);
            if ($path === $historical) {
                self::assertArrayNotHasKey('create_projection', $proof);
            } else {
                self::assertFalse($proof['create_projection']);
            }
            if ($sections !== null) {
                self::assertSame(['properties', 'access', 'activity', 'preview', 'grants', 'shares', 'revisions'], $proof['inspector_hints']);
            } else {
                self::assertArrayNotHasKey('inspector_hints', $proof);
            }
        }
        foreach ([[$inspector, null], [$inspector, ['unknown']], [$inspector, ['activity', 'activity']],
            [$historical, ['properties']], [$historical.'/extra', null], [$abilities.'/extra', null], [$abilities, ['properties']]] as [$path, $sections]) {
            self::assertSame(403, $this->sendChallenge($challenge($path, $sections))->getStatusCode());
        }
        foreach (['explain=view', 'other=1'] as $query) {
            self::assertSame(403, $this->sendChallenge($challenge($abilities, rawQuery: $query))->getStatusCode());
        }
        $hidden = $policy;
        $hidden['explicit_deny'] = ['abilities.edit'];
        $read->update(['field_policy_json' => json_encode($hidden, JSON_THROW_ON_ERROR)]);
        $this->refreshFixtureRole();
        self::assertSame(403, $this->sendChallenge($challenge($abilities))->getStatusCode());
        $read->update(['field_policy_json' => json_encode(['default_mode' => 'read_only'], JSON_THROW_ON_ERROR)]);
        $this->refreshFixtureRole();
        self::assertSame(403, $this->sendChallenge($challenge($historical))->getStatusCode());
        self::assertSame(403, $this->sendChallenge($challenge($inspector, ['properties']))->getStatusCode());
        self::assertSame(200, $this->sendChallenge($challenge('/api/vaulter/v1/files/'.$node.'/download'))->getStatusCode());
        self::assertSame(200, $this->sendChallenge($challenge($abilities))->getStatusCode());
        unset($policy['fields']['sections.activity.items.verb']);
        $read->update(['field_policy_json' => json_encode($policy, JSON_THROW_ON_ERROR)]);
        $this->refreshFixtureRole();
        $response = $this->sendChallenge($challenge($inspector, ['properties']));
        self::assertSame(200, $response->getStatusCode());
        $proof = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['properties', 'access', 'preview', 'grants', 'shares', 'revisions'], $proof['inspector_hints']);
        self::assertSame(403, $this->sendChallenge($challenge($inspector, ['activity']))->getStatusCode());
    }

    public function testDocumentAndSheetAdmissionUsesExactEditorFields(): void
    {
        $catalog = json_decode(file_get_contents(dirname(__DIR__, 5).'/architecture/manifests/access-catalog.json'), true, flags: JSON_THROW_ON_ERROR);
        $policy = $catalog['presets']['system.account_owner']['grants']['files.objects.read']['field_policy'];
        $read = $this->admin->table('access.role_permissions')->where('role_id', self::ROLE)->where('permission_key', 'files.objects.read');
        $read->update(['field_policy_json' => json_encode($policy, JSON_THROW_ON_ERROR)]);
        $this->refreshFixtureRole();
        $node = UuidV7::generate();
        $pin = UuidV7::generate();
        $state = '/api/v1/docs/'.$node.'/revision-state';
        $token = '/api/v1/docs/'.$node.'/collab-token';
        $sheet = '/api/v1/sheets/'.$node.'/projection';
        $challenge = function (string $path, string $method = 'GET', string $rawQuery = ''): string {
            $query = hash('sha256', $rawQuery);
            $fields = ['method' => $method, 'path' => $path, 'query_sha256' => $query];
            if ($method !== 'GET') {
                $fields += ['content_sha256' => hash('sha256', '{}'), 'headers_sha256' => hash('sha256', 'headers')];
            }
            $fields['request_sha256'] = hash('sha256', $method."\n".$path."\n".$query
                .($method === 'GET' ? '' : "\n".$fields['content_sha256']."\n".$fields['headers_sha256']));

            return $this->challenge($fields);
        };
        $history = '/api/vaulter/v1/documents/'.$node.'/revisions';
        $snapshot = $history.'/'.$pin;
        $sessions = '/api/v1/docs/'.$node.'/ai/sessions';
        $edits = '/api/v1/docs/'.$node.'/history-edits';
        foreach ([[$sessions, 'GET', 'state=active'], [$edits, 'GET', 'toRevisionId='.$pin],
            [$history, 'GET', ''], [$snapshot, 'GET', ''], [$state, 'GET', 'revisionId='.$pin], [$token, 'POST', ''], [$sheet, 'GET', 'sheet_id=main&range=A1']] as [$path, $method, $query]) {
            $response = $this->sendChallenge($challenge($path, $method, $query));
            self::assertSame(200, $response->getStatusCode());
            $proof = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('office_files.company_drive.read', $proof['capability']);
            self::assertArrayNotHasKey('seat', $proof);
            foreach (['can_create', 'create_projection', 'inspector_hints'] as $hint) {
                self::assertArrayNotHasKey($hint, $proof);
            }
        }
        foreach ([[$snapshot, 'GET', 'cursor=abc'], [$snapshot, 'POST', ''], [$state, 'POST', ''], [$state.'/other', 'GET', ''], [$token, 'GET', ''], [$token, 'POST', 'mode=write'],
            ['/api/v1/sheets/workbooks/'.$node.'/commands', 'POST', '']] as [$path, $method, $query]) {
            self::assertSame(403, $this->sendChallenge($challenge($path, $method, $query))->getStatusCode());
        }
        foreach (['document.content', 'document.revisions.created_by'] as $hidden) {
            $limited = $policy;
            unset($limited['fields'][$hidden]);
            $read->update(['field_policy_json' => json_encode($limited, JSON_THROW_ON_ERROR)]);
            $this->refreshFixtureRole();
            self::assertSame(403, $this->sendChallenge($challenge($snapshot))->getStatusCode());
            $protected = $hidden === 'document.content' ? $sessions : $edits;
            self::assertSame(403, $this->sendChallenge($challenge($protected))->getStatusCode());
        }
        $sheetOnly = ['default_mode' => 'hidden', 'fields' => array_filter($policy['fields'],
            static fn (string $field): bool => $field === 'sheet' || str_starts_with($field, 'sheet.'), ARRAY_FILTER_USE_KEY)];
        $read->update(['field_policy_json' => json_encode($sheetOnly, JSON_THROW_ON_ERROR)]);
        $this->refreshFixtureRole();
        self::assertSame(200, $this->sendChallenge($challenge($sheet, rawQuery: 'sheet_id=main&range=A1'))->getStatusCode());
        self::assertSame(403, $this->sendChallenge($challenge($state))->getStatusCode());
        $sheetOnly['explicit_deny'] = ['sheet.ranges.cells'];
        $read->update(['field_policy_json' => json_encode($sheetOnly, JSON_THROW_ON_ERROR)]);
        $this->refreshFixtureRole();
        self::assertSame(403, $this->sendChallenge($challenge($sheet, rawQuery: 'sheet_id=main&range=A1'))->getStatusCode());
    }

    public function testOwnerRequiresFreshSignedChallengeAndLiveCompanyGrant(): void
    {
        self::assertTrue($this->app->make(Kernel::class)->hasMiddleware(ContextRequestBoundaryMiddleware::class));
        $keys = new MountedWireKeys(new FileSecrets($this->keys));
        $challenge = $this->challenge();
        $response = $this->sendChallenge($challenge);
        self::assertSame(200, $response->getStatusCode());
        $body = $response->getContent();
        (new WireSignatureVerifier($keys))->verify('crm', $response->headers->get('FlexCrm-Admission-Sig'), "flexcrm:files-drive:proof:v1\n".$body);
        $proof = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(hash('sha256', $challenge), $proof['challenge_sha256']);
        self::assertSame($this->member, $proof['actor_id']);
        self::assertSame('office_files.company_drive.read', $proof['capability']);
        self::assertCount(8, $proof['versions']);
        self::assertFalse(str_contains($body, $this->token));
        $session = $this->admin->table('access.active_role_sessions')->where('id', $proof['versions']['session_id'])->first();
        self::assertNotNull($session);
        self::assertNull($session->session_id);
        self::assertSame(403, $this->sendChallenge($challenge)->getStatusCode());
        self::assertSame(403, $this->sendChallenge($this->challenge(), method: 'GET')->getStatusCode());
        self::assertSame(403, $this->sendChallenge($this->challenge(), $challenge)->getStatusCode());
        self::assertSame(403, $this->sendChallenge('{"issuer":"files",'.substr($this->challenge(), 1))->getStatusCode());
        foreach ([
            ['issued_ms' => 1, 'expires_ms' => 3001], ['role_id' => UuidV7::generate()],
            ['company_id' => $this->foreignCompany], ['account_id' => UuidV7::generate()],
            ['incarnation' => UuidV7::generate()], ['recovery_generation' => 'old'], ['method' => 'POST'],
            ['audience' => 'files'], ['credential_sha256' => hash('sha256', 'wrong')],
        ] as $invalid) {
            self::assertSame(403, $this->sendChallenge($this->challenge($invalid))->getStatusCode(), array_key_first($invalid));
        }
        $cache = $this->app['cache']->store('central');
        $cache->put('rev:global:'.$this->member, 2, 60);
        self::assertSame(403, $this->sendChallenge($this->challenge())->getStatusCode());
        $cache->forget('rev:global:'.$this->member);
        self::assertSame(200, $this->sendChallenge($this->challenge())->getStatusCode());
        $cacheRow = $this->admin->table('org.entitlement_cache')->where('id', 1);
        $cacheRow->update(['policy_epoch' => 2]);
        self::assertSame(403, $this->sendChallenge($this->challenge())->getStatusCode());
        $cacheRow->update(['policy_epoch' => 1]);
        self::assertSame(200, $this->sendChallenge($this->challenge())->getStatusCode());
        $this->admin->table('access.role_permissions')->where('role_id', self::ROLE)
            ->where('permission_key', 'files.objects.read')->update(['field_policy_json' => '{}']);
        self::assertSame(403, $this->sendChallenge($this->challenge())->getStatusCode());
        $this->admin->table('access.active_role_sessions')->where('id', $session->id)->update([
            'bound_role_revision' => $this->admin->table('access.roles')->where('id', self::ROLE)->value('role_revision'),
        ]);
        self::assertSame(403, $this->sendChallenge($this->challenge())->getStatusCode());
    }

    /** Separate process for the Files feature test. Only this process loads the CRM application. */
    public static function serve(): void
    {
        $owner = new self('testOwnerRequiresFreshSignedChallengeAndLiveCompanyGrant');
        $owner->setUp();
        try {
            $owner->serveRequests();
        } finally {
            if ($owner->uploadAuthoritiesPublished) {
                $tenant = $owner->app['redis']->connection($owner->app['config']->get('cache.stores.tenant.connection'));
                $tenant->del(RedisEntitlementSeatCache::snapshotKey(self::ACCOUNT), RedisEntitlementSeatCache::seatsHashKey(self::ACCOUNT, 1));
                $owner->stopQuotaOwner();
            }
            $owner->tearDown();
        }
    }

    /** Publish only fixture-scoped signed authorities using the real signers and cache. */
    private function publishUploadAuthorities(string $publicRing): void
    {
        require_once dirname(__DIR__, 5).'/modules/central/Entitlements/src/Application/Services/Ed25519SnapshotSigner.php';
        $pair = sodium_crypto_sign_keypair();
        $secret = sodium_crypto_sign_secretkey($pair);
        $public = sodium_crypto_sign_publickey($pair);
        $kid = 'files-upload-fixture';
        self::assertFileDoesNotExist($publicRing.'/keys.json');
        $this->uploadAuthoritiesPublished = true;
        $now = new DateTimeImmutable();
        try {
            $this->app['config']->set('entitlements.ed25519_public_keys', [$kid => $public]);
            $this->app->forgetInstance(SignedTariffGate::class);
            $signer = new SeatSigner();
            $snapshot = $signer->signSnapshot(
                accountId: self::ACCOUNT, incarnation: 1, snapshotRevision: 1, policyEpoch: 1,
                billingState: 'active', basePlan: ['slot_key' => 'plan:base', 'plan_code' => 'business',
                    'purchased_seats' => 1, 'grace_excess_seats' => 0, 'pool_epoch' => 1, 'grace_ends_at' => null],
                slots: [], features: [], limits: [], keyId: $kid, secretKey: $secret, issuedAt: $now,
            );
            $assignment = UuidV7::generate();
            $cache = $this->app->make(RedisEntitlementSeatCache::class);
            $cache->putSignedSnapshot(self::ACCOUNT, $snapshot['jcs_json']);
            $cache->warmSeatEpoch(self::ACCOUNT, 1, [[
                'id' => UuidV7::generate(), 'account_id' => self::ACCOUNT, 'cp_allocation_id' => $assignment,
                'slot_key' => 'plan:base', 'user_id' => $this->member, 'seat_ordinal' => 1, 'status' => 'active',
                'is_pinned' => false, 'custody_proof' => $signer->signCustodyProof(self::ACCOUNT, 'plan:base',
                    $this->member, $assignment, 1, $secret), 'signing_kid' => $kid, 'pool_epoch' => 1,
                'assigned_by' => null, 'assigned_at' => $now->format(DATE_ATOM), 'revoked_at' => null,
                'updated_at' => $now->format(DATE_ATOM),
            ]]);
        } finally {
            sodium_memzero($secret);
            sodium_memzero($pair);
        }
        $this->startQuotaOwner();
    }

    /** Central publishes through its own real Redis connection and never shares signing keys. */
    private function startQuotaOwner(): void
    {
        $root = dirname(__DIR__, 5);
        $this->quotaProcess = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', '-r', <<<'PHP'
            require 'apps/central/vendor/autoload.php';
            $app = require 'apps/central/bootstrap/app.php';
            $app->make(\Illuminate\Contracts\Http\Kernel::class)->bootstrap();
            $account = $argv[1];
            $ring = getenv('FLEXCRM_TEST_FILES_TARIFF_KEY_DIR').'/keys.json';
            if (is_file($ring)) {
                throw new \RuntimeException('Fixture tariff ring must be fresh.');
            }
            $pair = sodium_crypto_sign_keypair();
            $secret = sodium_crypto_sign_secretkey($pair);
            $kid = 'files-quota-fixture';
            $jcs = new \FlexChassis\Wire\Jcs\JcsCanonicalizer();
            $redis = $app['redis']->connection('central');
            try {
                $quota = (new \FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\Ed25519SnapshotSigner($jcs))->sign(
                    $account, 1, new \DateTimeImmutable(),
                    new \FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotPolicy('active', 'none', 'holding', null,
                        ['base:plan' => ['state' => 'active', 'plan_version' => 'enterprise@1']],
                        ['files.vault.enabled' => true], ['storage.gb.max' => '1']), $kid, $secret,
                );
                file_put_contents($ring, json_encode(['keys' => [$kid => ['status' => 'active',
                    'public_key' => base64_encode(sodium_crypto_sign_publickey($pair))]]], JSON_THROW_ON_ERROR));
                $redis->setex('ent:snap:v1:'.$account, 300, $quota->envelope($jcs));
                $redis->setex('ent:epoch:v1:'.$account, 300, '1');
                sodium_memzero($secret);
                sodium_memzero($pair);
                fwrite(STDOUT, "ready\n");
                fgets(STDIN);
            } finally {
                if (is_string($secret)) {
                    sodium_memzero($secret);
                }
                if (is_string($pair)) {
                    sodium_memzero($pair);
                }
                $redis->del('ent:snap:v1:'.$account, 'ent:epoch:v1:'.$account);
                if (is_file($ring)) {
                    unlink($ring);
                }
            }
            PHP, self::ACCOUNT], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $pipes, $root, array_replace(getenv(), [
                'DB_USERNAME' => 'cp_runtime', 'DB_PASSWORD' => getenv('FLEXCRM_DB_PASSWORD_CP_RUNTIME'),
                'DB_HOST' => getenv('FLEXCRM_DB_CONTROL_HOST'), 'DB_PORT' => getenv('FLEXCRM_DB_CONTROL_PORT'),
                'DB_DATABASE' => getenv('FLEXCRM_DB_CONTROL_DATABASE'), 'TEST_SERVICE_PATH' => $root.'/apps/central',
                'TEST_FRAMEWORK_AUTOLOAD' => $root.'/apps/central/vendor/autoload.php',
                'APP_PACKAGES_CACHE' => getenv('APP_PACKAGES_CACHE').'.quota',
                'APP_SERVICES_CACHE' => getenv('APP_SERVICES_CACHE').'.quota',
            ]));
        $this->quotaPipes = $pipes;
        self::assertIsResource($this->quotaProcess);
        self::assertSame("ready\n", fgets($pipes[1]));
    }

    private function stopQuotaOwner(): void
    {
        if (is_resource($this->quotaProcess)) {
            fclose($this->quotaPipes[0]);
            fclose($this->quotaPipes[1]);
            self::assertSame(0, proc_close($this->quotaProcess));
        }
    }

    private function serveRequests(): void
    {
        if (getenv('FLEXCRM_TEST_FILES_EXTENDED_READ') === '1') {
            $catalog = json_decode(file_get_contents(dirname(__DIR__, 5).'/architecture/manifests/access-catalog.json'), true, flags: JSON_THROW_ON_ERROR);
            $policy = $catalog['presets']['system.account_owner']['grants']['files.objects.read']['field_policy'];
            $this->admin->table('access.role_permissions')->where('role_id', self::ROLE)->where('permission_key', 'files.objects.read')
                ->update(['field_policy_json' => json_encode($policy, JSON_THROW_ON_ERROR)]);
            if (getenv('FLEXCRM_TEST_FILES_EXTENDED_WRITE') === '1') {
                $write = $catalog['presets']['system.account_owner']['grants']['files.objects.write']['field_policy'];
                $this->admin->table('access.role_permissions')->insert([
                    'account_id' => self::ACCOUNT, 'role_id' => self::ROLE, 'module_key' => 'files', 'entity_key' => 'objects',
                    'action' => 'write', 'permission_key' => 'files.objects.write', 'data_scope' => 'company', 'effect' => 'allow',
                    'field_policy_json' => json_encode($write, JSON_THROW_ON_ERROR),
                ]);
            }
            $this->refreshFixtureRole();
        }
        $publicRing = getenv('FLEXCRM_TEST_FILES_TARIFF_KEY_DIR');
        if (getenv('FLEXCRM_TEST_FILES_UPLOAD_AUTHORITIES') === '1') {
            self::assertIsString($publicRing);
            self::assertTrue(is_dir($publicRing) && is_writable($publicRing));
            $this->publishUploadAuthorities($publicRing);
        }
        $private = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $csr = openssl_csr_new(['commonName' => 'localhost'], $private);
        $certificate = openssl_csr_sign($csr, null, $private, 1, ['digest_alg' => 'sha256']);
        openssl_x509_export_to_file($certificate, $this->keys.'/ca.pem');
        openssl_pkey_export_to_file($private, $this->keys.'/tls.pem');
        $context = stream_context_create(['ssl' => [
            'local_cert' => $this->keys.'/ca.pem', 'local_pk' => $this->keys.'/tls.pem', 'verify_peer' => false,
        ]]);
        $server = stream_socket_server('tls://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
        $port = explode(':', stream_socket_get_name($server, false))[1];
        // Anonymous process pipes keep the SPA credential out of command lines and log files.
        fwrite(STDOUT, json_encode([
            'origin' => 'https://localhost:'.$port, 'mount' => $this->keys, 'assertion' => $this->token,
            'company' => self::COMPANY, 'role' => self::ROLE, 'database' => $this->database,
            'binding' => ['account_id' => self::ACCOUNT, 'resource_ref' => self::RESOURCE,
                'incarnation' => self::INCARNATION, 'recovery_generation' => self::GENERATION],
        ], JSON_THROW_ON_ERROR)."\n");
        $original = null;
        $restorePolicy = false;
        $restoreWritePolicy = null;
        while (($mode = fgets(STDIN)) !== false) {
            if ($this->admin->transactionLevel() > 0) {
                $this->admin->rollBack();
            }
            if ($restorePolicy) {
                $this->admin->table('org.entitlement_cache')->where('id', 1)->update(['policy_epoch' => 1]);
                $restorePolicy = false;
            }
            $mode = trim($mode);
            if ($restoreWritePolicy !== null || $mode === 'revision-only') {
                $grant = $this->admin->table('access.role_permissions')->where('role_id', self::ROLE)->where('permission_key', 'files.objects.write');
                if ($restoreWritePolicy !== null) {
                    self::assertSame(1, $grant->update(['field_policy_json' => $restoreWritePolicy]));
                    $restoreWritePolicy = null;
                }
                if ($mode === 'revision-only') {
                    $restoreWritePolicy = $grant->value('field_policy_json');
                    self::assertIsString($restoreWritePolicy);
                    $policy = ['default_mode' => 'hidden', 'fields' => [
                        'revisions' => ['mode' => 'read_only'],
                        'revisions.file' => ['mode' => 'read_write'],
                    ]];
                    self::assertSame(1, $grant->update(['field_policy_json' => json_encode($policy, JSON_THROW_ON_ERROR)]));
                }
                $this->refreshFixtureRole();
            }
            $socket = stream_socket_accept($server, 5);
            try {
                self::assertSame('POST '.FilesDriveAdmission::PATH.' HTTP/1.1', trim(fgets($socket)));
                $headers = [];
                while (($line = fgets($socket)) !== "\r\n") {
                    [$name, $value] = explode(':', $line, 2);
                    $headers[strtolower($name)] = trim($value);
                }
                $body = stream_get_contents($socket, (int) $headers['content-length']);
                $request = Request::create('https://localhost'.FilesDriveAdmission::PATH, 'POST', content: $body);
                $request->headers->add($headers);
                $response = $this->app->make(Kernel::class)->handle($request);
                $original ??= clone $response;
                $mode = trim($mode);
                if ($mode === 'replay') {
                    $response = $original;
                } elseif ($mode === 'tamper') {
                    $response->setContent(str_replace('company_drive.read', 'company_drive.write', $response->getContent()));
                } elseif ($mode === 'preview-wrong-route' || $mode === 'preview-invalid-type') {
                    $proof = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
                    $proof['can_create'] = $mode === 'preview-wrong-route' ? true : 'true';
                    $payload = (new JcsCanonicalizer())->canonicalizeValue($proof);
                    $response->setContent($payload);
                    $response->headers->set('FlexCrm-Admission-Sig', (new WireSigner(new MountedWireKeys(new FileSecrets($this->keys))))
                        ->sign('crm', "flexcrm:files-drive:proof:v1\n".$payload));
                } elseif (str_starts_with($mode, 'create-projection-')) {
                    $proof = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
                    if ($mode === 'create-projection-absent') {
                        unset($proof['create_projection']);
                    } else {
                        $proof['create_projection'] = $mode === 'create-projection-type' ? 'true' : true;
                    }
                    $payload = (new JcsCanonicalizer())->canonicalizeValue($proof);
                    $response->setContent($payload);
                    $response->headers->set('FlexCrm-Admission-Sig', (new WireSigner(new MountedWireKeys(new FileSecrets($this->keys))))
                        ->sign('crm', "flexcrm:files-drive:proof:v1\n".$payload));
                } elseif (str_starts_with($mode, 'inspector-hints-')) {
                    $proof = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
                    if ($mode === 'inspector-hints-absent') {
                        unset($proof['inspector_hints']);
                    } else {
                        $proof['inspector_hints'] = match ($mode) {
                            'inspector-hints-other-route' => [],
                            'inspector-hints-unknown' => ['unknown'],
                            'inspector-hints-duplicate' => ['properties', 'properties'],
                            'inspector-hints-out-of-order' => ['move', 'properties'],
                            'inspector-hints-object' => ['hint' => 'properties'],
                            'inspector-hints-empty-object' => (object) [],
                        };
                    }
                    $payload = (new JcsCanonicalizer())->canonicalizeValue($proof);
                    $response->setContent($payload);
                    $response->headers->set('FlexCrm-Admission-Sig', (new WireSigner(new MountedWireKeys(new FileSecrets($this->keys))))
                        ->sign('crm', "flexcrm:files-drive:proof:v1\n".$payload));
                } elseif ($mode === 'lock') {
                    $this->admin->beginTransaction();
                    self::assertNotNull($this->admin->table('access.user_role_assignments')
                        ->where('principal_id', $this->member)->where('role_id', self::ROLE)->lockForUpdate()->first());
                } elseif ($mode === 'session') {
                    $proof = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
                    self::assertSame(1, $this->admin->table('access.active_role_sessions')
                        ->where('id', $proof['versions']['session_id'])->increment('session_epoch'));
                } elseif ($mode === 'access' || $mode === 'scope') {
                    self::assertSame(1, $this->admin->table('access.epoch_fence')
                        ->where('principal_id', $this->member)->where('company_id', self::COMPANY)
                        ->increment($mode === 'access' ? 'access_epoch' : 'org_scope_epoch'));
                } elseif ($mode === 'hierarchy') {
                    self::assertSame(1, $this->admin->table('org.tree_meta')->where('id', 1)->increment('hierarchy_epoch'));
                } elseif ($mode === 'policy') {
                    self::assertSame(1, $this->admin->table('org.entitlement_cache')->where('id', 1)->increment('policy_epoch'));
                    $restorePolicy = true;
                } elseif ($mode === 'revoke') {
                    self::assertSame(200, $response->getStatusCode());
                    self::assertSame(1, $this->admin->table('access.user_role_assignments')
                        ->where('principal_id', $this->member)->where('role_id', self::ROLE)->update(['revoked_at' => now()]));
                }
                $response->headers->set('Connection', 'close');
                $response->headers->set('Content-Length', (string) strlen($response->getContent()));
                fwrite($socket, (string) $response);
            } finally {
                fclose($socket);
            }
        }
        if ($this->admin->transactionLevel() > 0) {
            $this->admin->rollBack();
        }
        fclose($server);
    }
}
