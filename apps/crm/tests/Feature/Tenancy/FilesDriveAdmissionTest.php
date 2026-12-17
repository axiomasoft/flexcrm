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

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(VerticalRegistry::class, new CompiledVerticalRegistry());
        $this->keys = sys_get_temp_dir().'/drive-admission-'.bin2hex(random_bytes(8));
        mkdir($this->keys, 0700);
        foreach (['crm', 'files'] as $cell) {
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
            $owner->tearDown();
        }
    }

    private function serveRequests(): void
    {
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
        while (($mode = fgets(STDIN)) !== false) {
            if ($this->admin->transactionLevel() > 0) {
                $this->admin->rollBack();
            }
            if ($restorePolicy) {
                $this->admin->table('org.entitlement_cache')->where('id', 1)->update(['policy_epoch' => 1]);
                $restorePolicy = false;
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
