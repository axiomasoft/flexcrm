<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Feature\Entitlements;

use DateTimeImmutable;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireInTransactionException;
use FlexChassis\Wire\Client\WireTransportException;
use FlexChassis\Wire\Client\WireTransportInterface;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Signing\InMemoryRingNonceStore;
use FlexChassis\Wire\Signing\KeyRingInterface;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\Signing\WireKey;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResponse;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SignedSnapshot;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotPolicy;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\Ed25519SnapshotSigner;
use FlexCrm\Modules\Organization\Infrastructure\Entitlements\Ed25519SnapshotVerifier;
use FlexCrm\Modules\Organization\Infrastructure\Entitlements\TenantEntitlementCacheRepository;
use FlexCrm\Modules\Organization\Infrastructure\Entitlements\ThreeTierEntitlementResolver;
use Illuminate\Database\PostgresConnection;
use Illuminate\Redis\Connections\Connection;
use InvalidArgumentException;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use stdClass;

$root = dirname(__DIR__, 5);
require_once $root.'/packages/runtime/src/bootstrap.php';
foreach ([
    'modules/central/Entitlements/src/Application/Snapshot/SnapshotPolicy.php',
    'modules/central/Entitlements/src/Application/Snapshot/SignedSnapshot.php',
    'modules/central/Entitlements/src/Infrastructure/Snapshot/Ed25519SnapshotSigner.php',
    'modules/crm/Organization/src/Contracts/SignedSnapshotVerifier.php',
    'modules/crm/Organization/src/Contracts/VerticalSlotReader.php',
    'modules/crm/Organization/src/Infrastructure/Entitlements/Ed25519SnapshotVerifier.php',
    'modules/crm/Organization/src/Infrastructure/Entitlements/TenantEntitlementCacheRepository.php',
    'modules/crm/Organization/src/Infrastructure/Entitlements/ThreeTierEntitlementResolver.php',
] as $file) {
    require_once $root.'/'.$file;
}

final class Ed25519SnapshotCryptoAndStalenessTest extends TestCase
{
    private SnapshotTestKeys $keys;

    protected function setUp(): void
    {
        $this->keys = new SnapshotTestKeys();
    }

    protected function tearDown(): void
    {
        $this->keys->close();
    }

    public function test_signed_wire_envelope_matches_schema_and_preserves_exact_limits(): void
    {
        $root = dirname(__DIR__, 5);
        if (!class_exists(Validator::class)) {
            require_once $root.'/vendor/autoload.php';
        }
        $snapshot = $this->keys->snapshot();
        $envelope = $snapshot->envelope($this->keys->jcs);
        $schema = file_get_contents($root.'/contracts/_shared/entitlement-snapshot.schema.json');
        $validator = new Validator();
        self::assertTrue($validator->validate(json_decode($envelope, flags: JSON_THROW_ON_ERROR), $schema)->isValid());
        $wireSchema = file_get_contents($root.'/contracts/central/wire/entitlements.schema.json');
        self::assertTrue($validator->validate(json_decode($envelope, flags: JSON_THROW_ON_ERROR), $wireSchema)->isValid());
        $claims = $this->keys->verifier()->verifyEnvelope(SnapshotTestKeys::ACCOUNT, $envelope);
        self::assertSame('900719925474099300', $claims->limits->{'crm.deals.max'});
        self::assertNull($claims->limits->{'crm.contacts.max'});
        self::assertFalse(sodium_crypto_sign_verify_detached(hex2bin($snapshot->signature), $snapshot->payload, $this->keys->public()));
        self::assertSame('{"😀":1,"":2}', $this->keys->jcs->canonicalize('{"":2,"😀":1}', zeroFloat: true));

        $this->expectException(InvalidArgumentException::class);
        new SnapshotPolicy('active', 'none', 'single', null, [
            'base:plan' => ['state' => 'active', 'plan_version' => 'solo'],
        ], [], ['crm.deals.max' => 1.0]);
    }

    public function test_snapshot_is_rejected_on_tamper_wrong_account_duplicate_keys_or_revocation(): void
    {
        $snapshot = $this->keys->snapshot();
        $verifier = $this->keys->verifier();
        $this->keys->status('verify_only');
        self::assertSame(5, $verifier->verify(SnapshotTestKeys::ACCOUNT, $snapshot->payload, $snapshot->signature)->policy_epoch);
        $badSig = ($snapshot->signature[0] === 'a' ? 'b' : 'a').substr($snapshot->signature, 1);
        foreach ([
            [$snapshot->payload, $badSig, SnapshotTestKeys::ACCOUNT],
            [str_replace('900719925474099300', '900719925474099301', $snapshot->payload), $snapshot->signature, SnapshotTestKeys::ACCOUNT],
            ['{"policy_epoch":5,'.substr($snapshot->payload, 1), $snapshot->signature, SnapshotTestKeys::ACCOUNT],
            [' '.$snapshot->payload, $snapshot->signature, SnapshotTestKeys::ACCOUNT],
            [$snapshot->payload, $snapshot->signature, '01940000-0000-7000-8000-000000000009'],
        ] as [$payload, $signature, $account]) {
            $this->assertProblem('entitlement_unverifiable', 403, static fn () => $verifier->verify($account, $payload, $signature));
        }
        $this->keys->status('revoked');
        $this->assertProblem('entitlement_unverifiable', 403,
            static fn () => $verifier->verify(SnapshotTestKeys::ACCOUNT, $snapshot->payload, $snapshot->signature));
        $this->keys->status(null);
        $this->assertProblem('entitlement_unverifiable', 403,
            static fn () => $verifier->verify(SnapshotTestKeys::ACCOUNT, $snapshot->payload, $snapshot->signature));
    }

    public function test_tenant_fallback_has_independent_read_and_write_deadlines(): void
    {
        $snapshot = $this->keys->snapshot();
        $repo = $this->createStub(TenantEntitlementCacheRepository::class);
        $repo->method('find')->willReturn($this->keys->row($snapshot));
        $account = SnapshotTestKeys::ACCOUNT;
        $start = SnapshotTestKeys::ISSUED;
        $redis = new SnapshotRedisDouble();
        $transport = new DownSnapshotWire();

        foreach ([299, 300, 899, 900] as $age) {
            $resolver = $this->resolver($redis, $repo, $transport, $start + $age);
            self::assertTrue($resolver->requireFeature($account, 'org.holding_mode')->stale);
        }
        $resolver = $this->resolver($redis, $repo, $transport, $start + 300);
        self::assertTrue($resolver->requireFeature($account, 'org.holding_mode', write: true)->stale);
        $resolver = $this->resolver($redis, $repo, $transport, $start + 301);
        $this->assertProblem('entitlement_snapshot_stale', 503,
            static fn () => $resolver->requireFeature($account, 'org.holding_mode', write: true));
        $resolver = $this->resolver($redis, $repo, $transport, $start + 901);
        $this->assertProblem('entitlement_snapshot_stale', 503, static fn () => $resolver->hasFeature($account, 'org.holding_mode'));
        self::assertSame(7, $transport->calls);
        self::assertSame(['ent:refresh:'.$account, '1', 'EX', 3, 'NX'], $redis->refreshArgs);
    }

    public function test_warm_cache_rejects_rollback_and_observes_kill_switch_on_next_frame(): void
    {
        $snapshot = $this->keys->snapshot();
        $repo = $this->createStub(TenantEntitlementCacheRepository::class);
        $repo->method('find')->willReturn($this->keys->row($snapshot));
        $account = SnapshotTestKeys::ACCOUNT;
        $redis = new SnapshotRedisDouble();
        $transport = new DownSnapshotWire();
        $resolver = $this->resolver($redis, $repo, $transport, SnapshotTestKeys::ISSUED + 1);
        $redis->values = [$this->keys->snapshot(4)->envelope($this->keys->jcs), null, '5'];
        $this->assertProblem('entitlement_unverifiable', 403, static fn () => $resolver->hasFeature($account, 'org.holding_mode'));
        $redis->values = [$snapshot->envelope($this->keys->jcs), null, '5'];
        $resolver->withinRequest(static function (ThreeTierEntitlementResolver $frame) use ($redis, $account): void {
            self::assertTrue($frame->hasFeature($account, 'org.holding_mode'));
            $redis->values[1] = '1';
            self::assertTrue($frame->hasFeature($account, 'org.holding_mode'));
            self::assertSame(2, $redis->reads);
        });
        $this->assertProblem('tariff_feature_disabled', 403,
            static fn () => $resolver->requireFeature($account, 'org.holding_mode'));
        self::assertSame(0, $transport->calls);
    }

    public function test_cold_refresh_verifies_the_wire_receipt_and_stores_the_new_signed_epoch(): void
    {
        $account = SnapshotTestKeys::ACCOUNT;
        $snapshot = $this->keys->snapshot(6);
        $transport = $this->signedSnapshotTransport($snapshot);
        $repo = $this->createMock(TenantEntitlementCacheRepository::class);
        $repo->expects(self::once())->method('find')->with($account)->willReturn($this->keys->row($this->keys->snapshot()));
        $repo->expects(self::once())->method('store')
            ->with($account, self::callback(static fn (stdClass $claims): bool => $claims->policy_epoch === 6),
                $snapshot->payload, $snapshot->signature)->willReturn(true);
        $resolver = $this->resolver(new SnapshotRedisDouble(), $repo, $transport, SnapshotTestKeys::ISSUED + 100);
        $decision = $resolver->requireFeature($account, 'org.holding_mode');
        self::assertSame(6, $decision->policyEpoch);
        self::assertFalse($decision->stale);
    }

    /** @return iterable<string, array{int, ?string, ?int}> */
    public static function minimumEpochs(): iterable
    {
        yield 'caller' => [7, null, null];
        yield 'Redis' => [1, '7', null];
        yield 'tenant database' => [1, null, 7];
    }

    #[DataProvider('minimumEpochs')]
    public function test_cold_refresh_rejects_an_older_signed_epoch_before_storage(
        int $minimum,
        ?string $redisEpoch,
        ?int $storedEpoch,
    ): void {
        $redis = new SnapshotRedisDouble();
        $redis->values = [null, null, $redisEpoch];
        $repo = $this->createMock(TenantEntitlementCacheRepository::class);
        $row = $storedEpoch === null ? null : $this->keys->row($this->keys->snapshot($storedEpoch));
        $repo->method('find')->willReturn($row);
        $repo->expects(self::never())->method('store');
        $transport = $this->signedSnapshotTransport($this->keys->snapshot(6));
        $resolver = $this->resolver($redis, $repo, $transport, SnapshotTestKeys::ISSUED + 100);

        $this->assertProblem('entitlement_unverifiable', 403, static fn () =>
            $resolver->requireFeature(SnapshotTestKeys::ACCOUNT, 'org.holding_mode', minimumEpoch: $minimum));
    }

    public function test_open_tenant_transaction_blocks_cache_and_wire_work(): void
    {
        $db = $this->createStub(PostgresConnection::class);
        $db->method('transactionLevel')->willReturn(1);
        $redis = new SnapshotRedisDouble();
        $repo = $this->createMock(TenantEntitlementCacheRepository::class);
        $repo->expects(self::never())->method('find');
        $transport = new DownSnapshotWire();
        $resolver = new ThreeTierEntitlementResolver($redis, SnapshotTestKeys::wire($transport, static fn () => [$db]),
            SnapshotTestKeys::context(...), $repo, $this->keys->verifier());

        try {
            $resolver->hasFeature(SnapshotTestKeys::ACCOUNT, 'org.holding_mode');
            self::fail('Expected the Tx0 guard to reject the lookup.');
        } catch (WireInTransactionException) {
            self::assertSame(0, $redis->reads);
            self::assertSame(0, $transport->calls);
        }
    }

    public function test_signer_checks_the_mounted_seed_against_the_registered_public_key(): void
    {
        $seed = random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES);
        $directory = sys_get_temp_dir().'/flexcrm-p32-sign-'.bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $file = $directory.'/keys.json';
        $id = SnapshotTestKeys::KEY;
        try {
            file_put_contents($file, json_encode(['active' => $id, 'keys' => [$id => base64_encode($seed)]], JSON_THROW_ON_ERROR));
            $mount = new FileSecrets($directory);
            $signer = new Ed25519SnapshotSigner($this->keys->jcs);
            $pair = sodium_crypto_sign_seed_keypair($seed);
            self::assertInstanceOf(\Closure::class, $signer->prepare($mount, $id, bin2hex(sodium_crypto_sign_publickey($pair))));
            sodium_memzero($pair);
            $this->expectException(\RuntimeException::class);
            $signer->prepare($mount, $id, bin2hex($this->keys->public()));
        } finally {
            sodium_memzero($seed);
            unlink($file);
            rmdir($directory);
        }
    }

    private function signedSnapshotTransport(SignedSnapshot $snapshot): WireTransportInterface
    {
        $data = json_decode($snapshot->envelope($this->keys->jcs), flags: JSON_THROW_ON_ERROR);

        return new class($data, SnapshotTestKeys::wireProtocol('central')) implements WireTransportInterface {
            public function __construct(private readonly stdClass $data, private readonly WireProtocol $server) {}

            public function send(WireRequest $request, string $audienceCell, int $timeoutMs): WireResponse
            {
                TestCase::assertSame('central', $audienceCell);
                TestCase::assertSame('', $request->body);
                $operation = new WireOperation('cp.entitlements.get_signed_snapshot', 'GET',
                    '/internal/v1/entitlements/'.SnapshotTestKeys::ACCOUNT.'/snapshot', false, true);
                $call = $this->server->verifyRequest($request, $operation);

                return $this->server->response($call, WireResult::applied($this->data, revision: $this->data->policy_epoch));
            }
        };
    }

    private function resolver(
        SnapshotRedisDouble $redis, TenantEntitlementCacheRepository $repo, WireTransportInterface $transport, int $now,
    ): ThreeTierEntitlementResolver {
        return new ThreeTierEntitlementResolver(
            $redis, SnapshotTestKeys::wire($transport), SnapshotTestKeys::context(...), $repo, $this->keys->verifier(), static fn () => $now,
        );
    }

    private function assertProblem(string $code, int $status, callable $work): void
    {
        try {
            $work();
            self::fail('Expected entitlement request to fail.');
        } catch (WireError $error) {
            self::assertSame($code, $error->errorCode);
            self::assertSame($status, $error->status);
            self::assertSame($status === 503, $error->retryable);
        }
    }
}

final class SnapshotTestKeys
{
    public const string ACCOUNT = '01940000-0000-7000-8000-000000000003';
    public const string KEY = 'flexcrm:ed25519:2026-01:p32-test';
    public const int ISSUED = 1_800_000_000;

    public readonly JcsCanonicalizer $jcs;
    private readonly string $pair;
    private readonly string $directory;

    public function __construct()
    {
        $this->jcs = new JcsCanonicalizer();
        $this->pair = sodium_crypto_sign_keypair();
        $this->directory = sys_get_temp_dir().'/flexcrm-p32-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        $this->status('active');
    }

    public function status(?string $status): void
    {
        $keys = $status === null ? [] : [self::KEY => ['status' => $status, 'public_key' => base64_encode($this->public())]];
        $next = $this->directory.'/next.json';
        file_put_contents($next, json_encode(['keys' => (object) $keys], JSON_THROW_ON_ERROR));
        rename($next, $this->directory.'/keys.json');
    }

    public function close(): void
    {
        unlink($this->directory.'/keys.json');
        rmdir($this->directory);
    }

    public function public(): string
    {
        return sodium_crypto_sign_publickey($this->pair);
    }

    public function verifier(): Ed25519SnapshotVerifier
    {
        return new Ed25519SnapshotVerifier($this->jcs, new FileSecrets($this->directory), new NullLogger());
    }

    public function snapshot(int $epoch = 5, ?array $features = null): SignedSnapshot
    {
        $policy = new SnapshotPolicy('active', 'none', 'single', null, [
            'base:plan' => ['state' => 'active', 'plan_version' => 'solo@2026-01'],
        ], $features ?? ['org.holding_mode' => true, 'vert.construction.enabled' => false], [
            'crm.deals.max' => '900719925474099300', 'crm.contacts.max' => null,
        ]);

        return (new Ed25519SnapshotSigner($this->jcs))->sign(
            self::ACCOUNT, $epoch, new DateTimeImmutable('@'.self::ISSUED), $policy, self::KEY, sodium_crypto_sign_secretkey($this->pair),
        );
    }

    public function row(SignedSnapshot $snapshot): stdClass
    {
        return (object) [
            'account_id' => self::ACCOUNT, 'policy_epoch' => $snapshot->claims()->policy_epoch, 'payload_jcs' => $snapshot->payload,
            'ed25519_sig' => $snapshot->signature, 'key_id' => self::KEY,
        ];
    }

    public static function wire(WireTransportInterface $transport, ?\Closure $activeConnections = null): WireClient
    {
        return new WireClient(self::wireProtocol('crm'), $transport, $activeConnections ?? static fn () => []);
    }

    public static function wireProtocol(string $cell): WireProtocol
    {
        $keys = new class implements KeyRingInterface {
            public function signingKey(string $issuerCell): WireKey
            {
                return new WireKey('p32-test', str_repeat('k', 32));
            }

            public function verificationKey(string $issuerCell, string $kid): ?WireKey
            {
                return $this->signingKey($issuerCell);
            }
        };

        return new WireProtocol(self::headers($cell), $keys, nonceStore: new InMemoryRingNonceStore());
    }

    public static function context(string $account): WireContext
    {
        $headers = self::headers('crm');

        return WireContext::fromClaims([
            'account_id' => $account, 'incarnation' => 'test-incarnation',
            $headers->scopeIdClaim => null, $headers->scopeModeClaim => 'system',
            'actor_id' => self::ACCOUNT, 'active_role_id' => null, 'active_role_slug' => null, 'role_revision' => 0, 'policy_epoch' => 1,
            'access_epoch' => 0, 'org_epoch' => 0, 'issuer_cell' => 'crm', 'audience_cell' => 'central',
            'issued_at_unix_ms' => 0, 'nonce' => str_repeat('a', 16), 'hop_count' => 0,
        ], $headers, accountLevel: true);
    }

    private static function headers(string $cell): WireHeaderConfig
    {
        return new WireHeaderConfig('FlexCrm', $cell, ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central', signatureSuffix: 'Context-Sig');
    }
}

final class SnapshotRedisDouble extends Connection
{
    public array $values = [null, null, null];
    public array $refreshArgs = [];
    public int $reads = 0;

    public function createSubscription($channels, \Closure $callback, $method = 'subscribe')
    {
        throw new \LogicException('Unexpected Redis subscription.');
    }

    public function mget(array $keys): array
    {
        $this->reads++;

        return $this->values;
    }

    public function set(...$args): bool
    {
        $this->refreshArgs = $args;

        return true;
    }
}

final class DownSnapshotWire implements WireTransportInterface
{
    public int $calls = 0;

    public function send(WireRequest $request, string $audienceCell, int $timeoutMs): WireResponse
    {
        $this->calls++;
        throw WireTransportException::unavailable();
    }
}
