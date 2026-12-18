<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tests;

use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Runtime\Bootstrap\CellRuntimeBindings;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Runtime\Entitlements\RedisSignedEntitlementGate;
use FlexChassis\Runtime\Tenancy\CellProcessScope;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Server\PgAccessEpochFence;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use Illuminate\Contracts\Redis\Connection;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RedisSignedEntitlementGateTest extends TestCase
{
    private const string ACCOUNT_ID = '0194f3a0-0002-7000-8000-000000000003';
    private const string KEY_ID = 'ent-key-1';

    public function testPositiveVerifiesSignedSnapshotReadsNeutralRedisKeysAndEnforcesKillSwitches(): void
    {
        $secretDir = $this->tempDir();
        $pair = sodium_crypto_sign_keypair();
        $publicKey = sodium_crypto_sign_publickey($pair);
        $secretKey = sodium_crypto_sign_secretkey($pair);

        try {
            file_put_contents($secretDir.'/keys.json', json_encode([
                'active' => self::KEY_ID,
                'keys' => [
                    self::KEY_ID => [
                        'status' => 'active',
                        'public_key' => base64_encode($publicKey),
                    ],
                ],
            ], JSON_THROW_ON_ERROR));

            $jcs = new JcsCanonicalizer();
            $issuedAt = time() - 10;
            $unsigned = [
                'schema_version' => 1,
                'signing_alg' => 'Ed25519',
                'key_id' => self::KEY_ID,
                'account_id' => self::ACCOUNT_ID,
                'policy_epoch' => 7,
                'issued_at' => gmdate(DATE_ATOM, $issuedAt),
                'expires_at' => gmdate(DATE_ATOM, $issuedAt + 300),
                'features' => [
                    'alpha.enabled' => true,
                    'beta.enabled' => true,
                    'gamma.enabled' => false,
                ],
                'limits' => [
                    'alpha.quota' => '42',
                    'beta.quota' => '100',
                    'unlimited.quota' => null,
                ],
            ];
            $canonicalUnsigned = $jcs->canonicalize(json_encode($unsigned, JSON_THROW_ON_ERROR), zeroFloat: true);
            $signature = sodium_crypto_sign_detached('custom-prefix:entitlement_snapshot:v1:'.$canonicalUnsigned, $secretKey);
            $signed = $unsigned + ['signature_ed25519' => base64_encode($signature)];
            $snapshotJson = $jcs->canonicalize(json_encode($signed, JSON_THROW_ON_ERROR), zeroFloat: true);

            $conn = $this->redisConnectionDouble([$snapshotJson, '7', null, '1', null, null, null, null]);

            $redis = $this->createMock(RedisFactory::class);
            $redis->expects(self::once())->method('connection')->with('central_pool')->willReturn($conn);

            $gate = new RedisSignedEntitlementGate(
                redis: $redis,
                hygiene: new ConnectionHygiene($this->dbStub()),
                secretDir: $secretDir,
                allowedKeyIds: [self::KEY_ID],
                redisConnection: 'central_pool',
                jcs: $jcs,
                signaturePrefix: 'custom-prefix:entitlement_snapshot:v1:',
                allowedFeatures: ['alpha.enabled', 'beta.enabled', 'gamma.enabled', 'alpha.quota', 'beta.quota', 'unlimited.quota'],
            );

            self::assertTrue($gate->hasFeature(self::ACCOUNT_ID, 'alpha.enabled'));
            $gate->requireFeature(self::ACCOUNT_ID, 'alpha.enabled');
            self::assertFalse($gate->hasFeature(self::ACCOUNT_ID, 'beta.enabled'));
            self::assertFalse($gate->hasFeature(self::ACCOUNT_ID, 'gamma.enabled'));
            self::assertSame('42', $gate->limitFor(self::ACCOUNT_ID, 'alpha.quota'));
            self::assertSame('0', $gate->limitFor(self::ACCOUNT_ID, 'beta.enabled'));
            self::assertNull($gate->limitFor(self::ACCOUNT_ID, 'unlimited.quota'));

            self::assertSame(1, $conn->mgetCalls);
            self::assertSame([
                'ent:snap:v1:'.self::ACCOUNT_ID,
                'ent:epoch:v1:'.self::ACCOUNT_ID,
                'ent:kill:v1:'.self::ACCOUNT_ID.':alpha.enabled',
                'ent:kill:v1:'.self::ACCOUNT_ID.':beta.enabled',
                'ent:kill:v1:'.self::ACCOUNT_ID.':gamma.enabled',
                'ent:kill:v1:'.self::ACCOUNT_ID.':alpha.quota',
                'ent:kill:v1:'.self::ACCOUNT_ID.':beta.quota',
                'ent:kill:v1:'.self::ACCOUNT_ID.':unlimited.quota',
            ], $conn->capturedKeys);
        } finally {
            $this->removeDir($secretDir);
        }
    }

    public function testAllLookupsRequireTheMinimumPolicyEpochIncludingWarmCache(): void
    {
        $secretDir = $this->tempDir();
        $pair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($pair);
        $jcs = new JcsCanonicalizer();
        try {
            file_put_contents($secretDir.'/keys.json', json_encode([
                'keys' => [self::KEY_ID => ['status' => 'active', 'public_key' => base64_encode(sodium_crypto_sign_publickey($pair))]],
            ], JSON_THROW_ON_ERROR));
            $snapshot = static function (int $epoch) use ($secretKey, $jcs): array {
                $issued = time() - 10;
                $claims = [
                    'schema_version' => 1, 'signing_alg' => 'Ed25519', 'key_id' => self::KEY_ID,
                    'account_id' => self::ACCOUNT_ID, 'policy_epoch' => $epoch,
                    'issued_at' => gmdate(DATE_ATOM, $issued), 'expires_at' => gmdate(DATE_ATOM, $issued + 300),
                    'features' => ['alpha.enabled' => true], 'limits' => ['alpha.quota' => (string) $epoch],
                ];
                $canonical = $jcs->canonicalize(json_encode($claims, JSON_THROW_ON_ERROR), zeroFloat: true);
                $claims['signature_ed25519'] = base64_encode(sodium_crypto_sign_detached('entitlement_snapshot:v1:'.$canonical, $secretKey));

                return [$jcs->canonicalize(json_encode($claims, JSON_THROW_ON_ERROR), zeroFloat: true), (string) $epoch, null, null];
            };
            $conn = $this->redisConnectionDouble($snapshot(7));
            $redis = $this->createStub(RedisFactory::class);
            $redis->method('connection')->willReturn($conn);
            $gate = new RedisSignedEntitlementGate(
                redis: $redis, hygiene: new ConnectionHygiene($this->dbStub()), secretDir: $secretDir,
                allowedKeyIds: [self::KEY_ID], jcs: $jcs, allowedFeatures: ['alpha.enabled', 'alpha.quota'],
            );
            self::assertTrue($gate->hasFeature(self::ACCOUNT_ID, 'alpha.enabled', minimumEpoch: 7));
            self::assertSame(7, $gate->requireFeature(self::ACCOUNT_ID, 'alpha.enabled', minimumEpoch: 7)->policyEpoch);
            self::assertSame('7', $gate->limitFor(self::ACCOUNT_ID, 'alpha.quota', minimumEpoch: 7));
            self::assertSame(1, $conn->mgetCalls);
            $conn->values = $snapshot(8);
            self::assertSame(8, $gate->requireFeature(self::ACCOUNT_ID, 'alpha.enabled', minimumEpoch: 8)->policyEpoch);
            self::assertSame(2, $conn->mgetCalls);
            $conn->values = $snapshot(9);
            self::assertSame('9', $gate->limitFor(self::ACCOUNT_ID, 'alpha.quota', minimumEpoch: 9));
            self::assertSame(3, $conn->mgetCalls);
            $conn->values = $snapshot(10);
            self::assertTrue($gate->hasFeature(self::ACCOUNT_ID, 'alpha.enabled', minimumEpoch: 10));
            self::assertSame(4, $conn->mgetCalls);

            foreach ([
                static fn ($gate) => $gate->hasFeature(self::ACCOUNT_ID, 'alpha.enabled', minimumEpoch: 11),
                static fn ($gate) => $gate->requireFeature(self::ACCOUNT_ID, 'alpha.enabled', minimumEpoch: 11),
                static fn ($gate) => $gate->limitFor(self::ACCOUNT_ID, 'alpha.quota', minimumEpoch: 11),
            ] as $lookup) {
                $fresh = new RedisSignedEntitlementGate(
                    redis: $redis, hygiene: new ConnectionHygiene($this->dbStub()), secretDir: $secretDir,
                    allowedKeyIds: [self::KEY_ID], jcs: $jcs, allowedFeatures: ['alpha.enabled', 'alpha.quota'],
                );
                $before = $conn->mgetCalls;
                foreach ([$gate, $fresh] as $current) {
                    try {
                        $lookup($current);
                        self::fail('A snapshot below the policy floor was admitted.');
                    } catch (RuntimeException $error) {
                        self::assertSame('Entitlement snapshot is below the required policy epoch.', $error->getMessage());
                    }
                }
                self::assertSame($before + 2, $conn->mgetCalls);
                self::assertTrue($fresh->hasFeature(self::ACCOUNT_ID, 'alpha.enabled', minimumEpoch: 10));
                // A failed fresh lookup must not have populated a reusable snapshot.
                self::assertSame($before + 3, $conn->mgetCalls);
            }
        } finally {
            sodium_memzero($secretKey);
            sodium_memzero($pair);
            $this->removeDir($secretDir);
        }
    }

    public function testFailsClosedWhenKeysFileIsMissing(): void
    {
        $missingDir = $this->tempDir().'/missing';
        $jcs = new JcsCanonicalizer();
        $issuedAt = time() - 10;
        $snapshot = $jcs->canonicalize(json_encode([
            'schema_version' => 1,
            'signing_alg' => 'Ed25519',
            'key_id' => self::KEY_ID,
            'account_id' => self::ACCOUNT_ID,
            'policy_epoch' => 1,
            'issued_at' => gmdate(DATE_ATOM, $issuedAt),
            'expires_at' => gmdate(DATE_ATOM, $issuedAt + 300),
            'features' => ['alpha.enabled' => true],
            'limits' => new \stdClass(),
            'signature_ed25519' => base64_encode(str_repeat('a', SODIUM_CRYPTO_SIGN_BYTES)),
        ], JSON_THROW_ON_ERROR), zeroFloat: true);

        $conn = $this->redisConnectionDouble([$snapshot, '1', null]);
        $redis = $this->createStub(RedisFactory::class);
        $redis->method('connection')->willReturn($conn);

        $gate = new RedisSignedEntitlementGate(
            redis: $redis,
            hygiene: new ConnectionHygiene($this->dbStub()),
            secretDir: $missingDir,
            allowedKeyIds: [self::KEY_ID],
            jcs: $jcs,
        );

        $this->expectException(RuntimeException::class);
        $gate->hasFeature(self::ACCOUNT_ID, 'alpha.enabled');
    }

    public function testFailsClosedOnUnknownOrDisallowedKeyId(): void
    {
        $secretDir = $this->tempDir();
        $pair = sodium_crypto_sign_keypair();
        $publicKey = sodium_crypto_sign_publickey($pair);
        $secretKey = sodium_crypto_sign_secretkey($pair);

        try {
            file_put_contents($secretDir.'/keys.json', json_encode([
                'active' => 'unknown-kid',
                'keys' => [
                    'unknown-kid' => [
                        'status' => 'active',
                        'public_key' => base64_encode($publicKey),
                    ],
                ],
            ], JSON_THROW_ON_ERROR));

            $jcs = new JcsCanonicalizer();
            $issuedAt = time() - 10;
            $unsigned = [
                'schema_version' => 1,
                'signing_alg' => 'Ed25519',
                'key_id' => 'unknown-kid',
                'account_id' => self::ACCOUNT_ID,
                'policy_epoch' => 3,
                'issued_at' => gmdate(DATE_ATOM, $issuedAt),
                'expires_at' => gmdate(DATE_ATOM, $issuedAt + 300),
                'features' => ['alpha.enabled' => true],
                'limits' => new \stdClass(),
            ];
            $canonical = $jcs->canonicalize(json_encode($unsigned, JSON_THROW_ON_ERROR), zeroFloat: true);
            $sig = sodium_crypto_sign_detached('entitlement_snapshot:v1:'.$canonical, $secretKey);
            $snapshot = $jcs->canonicalize(json_encode($unsigned + ['signature_ed25519' => base64_encode($sig)], JSON_THROW_ON_ERROR), zeroFloat: true);

            $conn = $this->redisConnectionDouble([$snapshot, '3', null]);
            $redis = $this->createStub(RedisFactory::class);
            $redis->method('connection')->willReturn($conn);

            $gate = new RedisSignedEntitlementGate(
                redis: $redis,
                hygiene: new ConnectionHygiene($this->dbStub()),
                secretDir: $secretDir,
                allowedKeyIds: [self::KEY_ID],
                jcs: $jcs,
            );

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Entitlement key ID is not allowed.');
            $gate->hasFeature(self::ACCOUNT_ID, 'alpha.enabled');
        } finally {
            $this->removeDir($secretDir);
        }
    }

    public function testCellRuntimeBindingsRegistersNeutralChassisServices(): void
    {
        $app = new Application(sys_get_temp_dir());
        $app->instance('redis', $this->createStub(RedisFactory::class));
        $db = $this->dbStub();
        $app->instance(ConnectionHygiene::class, new ConnectionHygiene($db));
        $app->instance(DatabaseManager::class, $db);

        CellRuntimeBindings::register(
            $app,
            cell: 'alpha',
            peers: ['beta' => 'https://beta.internal'],
            secretsDir: '/run/secrets/alpha',
        );

        self::assertTrue($app->bound(TariffGatePort::class));
        self::assertInstanceOf(RedisSignedEntitlementGate::class, $app->make(TariffGatePort::class));
        self::assertInstanceOf(CellProcessScope::class, $app->make(CellProcessScope::class));
        self::assertInstanceOf(PgAccessEpochFence::class, $app->make(PgAccessEpochFence::class));
        self::assertInstanceOf(WireHeaderConfig::class, $app->make(WireHeaderConfig::class));
        self::assertInstanceOf(WireClient::class, $app->make(WireClient::class));
    }

    private function dbStub(): DatabaseManager
    {
        $db = $this->createStub(DatabaseManager::class);
        $db->method('getConnections')->willReturn([]);

        return $db;
    }

    private function tempDir(): string
    {
        $dir = sys_get_temp_dir().'/entitlement-gate-'.bin2hex(random_bytes(8));
        mkdir($dir, 0700, true);

        return $dir;
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir.'/'.$entry;
            is_dir($path) ? $this->removeDir($path) : unlink($path);
        }
        rmdir($dir);
    }

    /**
     * Explicit Connection test double declaring mget() (Illuminate\Contracts\Redis\Connection omits it).
     *
     * @param list<?string> $values
     */
    private function redisConnectionDouble(array $values): Connection
    {
        return new class ($values) implements Connection {
            /** @var list<string> */
            public array $capturedKeys = [];
            public int $mgetCalls = 0;

            /** @param list<?string> $values */
            public function __construct(public array $values) {}

            /**
             * @param list<string> $keys
             * @return list<?string>
             */
            public function mget(array $keys): array
            {
                $this->capturedKeys = $keys;
                ++$this->mgetCalls;

                return $this->values;
            }

            public function subscribe($channels, \Closure $callback): void
            {
                throw new \LogicException('Unexpected Redis subscribe.');
            }

            public function psubscribe($channels, \Closure $callback): void
            {
                throw new \LogicException('Unexpected Redis psubscribe.');
            }

            public function command($method, array $parameters = []): mixed
            {
                throw new \LogicException('Unexpected Redis command.');
            }
        };
    }
}
