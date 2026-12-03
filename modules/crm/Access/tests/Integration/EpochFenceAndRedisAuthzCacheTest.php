<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Tests\Integration;

use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Access\Domain\ValueObjects\AuthzContextToken;
use FlexCrm\Modules\Access\Domain\ValueObjects\EpochVector;
use FlexCrm\Modules\Access\Infrastructure\Cache\RedisAuthzEpochCache;
use FlexCrm\Modules\Access\Infrastructure\Persistence\PgActiveRoleSessionRepository;
use FlexCrm\Modules\Access\Infrastructure\Persistence\PgEpochFenceRepository;
use Illuminate\Database\PostgresConnection;
use Illuminate\Redis\Connectors\PhpRedisConnector;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Live PG 19 + Redis 7 integration test covering:
 * 1. 1-RTT Lua `read_authz_context.lua` (`EVALSHA_RO`) returning Ed25519-signed `AuthzContextToken` (`< 1.5 KiB`).
 * 2. PG 19 `access.verify_epoch_fence_v1` returning `matched = true` on aligned epochs and `matched = false`
 *    when `role_epoch` advances in PG 19 ahead of Redis (`409 access.epoch_fence_stale` race).
 * 3. Fail-closed Ed25519 tamper rejection when 1 byte of `AuthzContextToken` is modified in Redis.
 */
#[Group('pg-integration')]
final class EpochFenceAndRedisAuthzCacheTest extends TestCase
{
    private const string ACCOUNT_ID = '0194f3a0-0020-7000-8000-000000000001';
    private const string COMPANY_ID = '0194f3a0-0020-7000-8000-000000000002';
    private const string ACTOR_ID = '0194f3a0-0020-7000-8000-000000000003';
    private const string ROLE_ID = '0194f3a0-0020-7000-8000-000000000004';
    private const string SESSION_ID = '0194f3a0-0020-7000-8000-000000000005';
    private const string CATALOG_HASH = 'fedcba9876543210';

    private ?PostgresConnection $db = null;
    private ?RedisAuthzEpochCache $cache = null;

    protected function setUp(): void
    {
        parent::setUp();

        $dsn = getenv('FLEXCRM_PG19_TEST_DSN');
        $redisHost = getenv('FLEXCRM_REDIS_TEST_HOST');
        if (!is_string($dsn) || $dsn === '' || !is_string($redisHost) || $redisHost === '') {
            self::fail('Live PG 19 (FLEXCRM_PG19_TEST_DSN) and Redis (FLEXCRM_REDIS_TEST_HOST) are not configured.');
        }

        $pdo = new PDO(
            $dsn,
            getenv('FLEXCRM_PG19_TEST_USER') ?: 'postgres',
            getenv('FLEXCRM_PG19_TEST_PASSWORD') ?: '',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $this->db = new PostgresConnection($pdo, getenv('FLEXCRM_PG19_TEST_DB') ?: 'flexcrm_test_e62');

        $pdo->exec('CREATE SCHEMA IF NOT EXISTS ext; CREATE EXTENSION IF NOT EXISTS ltree SCHEMA ext; CREATE EXTENSION IF NOT EXISTS btree_gist SCHEMA ext;');
        $pdo->exec('CREATE SCHEMA IF NOT EXISTS access;');
        $migration = require dirname(__DIR__, 5).'/apps/crm/database/migrations/2026_12_01_000602_create_access_roles_scopes_epochs_and_antilockout.php';
        $upTenant = new ReflectionMethod($migration, 'upTenant');
        $pdo->beginTransaction();
        try {
            $upTenant->invoke($migration, $this->db, new RlsPolicyBuilder($this->db, 'access'));
            $pdo->commit();
        } catch (\Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }

        $redisConn = (new PhpRedisConnector())->connect([
            'host' => $redisHost,
            'port' => (int) (getenv('FLEXCRM_REDIS_TEST_PORT') ?: 6379),
            'database' => (int) (getenv('FLEXCRM_REDIS_TEST_DB') ?: 0),
        ], []);
        $this->cache = new RedisAuthzEpochCache($redisConn);
    }

    public function test_1rtt_lua_read_signed_token_pg19_fence_match_stale_drift_and_tamper_rejection(): void
    {
        self::assertNotNull($this->db);
        self::assertNotNull($this->cache);

        $keypair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($keypair);
        $publicKey = sodium_crypto_sign_publickey($keypair);

        $epochRepo = new PgEpochFenceRepository($this->db);
        $sessionRepo = new PgActiveRoleSessionRepository($this->db);

        $epochRepo->ensureAccountEpoch(self::ACCOUNT_ID, self::CATALOG_HASH);
        $epochRepo->ensureSubjectEpoch(self::ACCOUNT_ID, self::ACTOR_ID);
        $sessionRepo->upsertSession([
            'account_id' => self::ACCOUNT_ID,
            'session_id' => self::SESSION_ID,
            'user_id' => self::ACTOR_ID,
            'active_role_id' => self::ROLE_ID,
            'fallback_role_id' => null,
            'active_assignment_id' => null,
            'bound_company_id' => self::COMPANY_ID,
            'role_epoch' => 1,
            'updated_at' => '',
        ]);

        $pgVector = $epochRepo->readVector(self::ACCOUNT_ID, self::ACTOR_ID);
        self::assertNotNull($pgVector);
        $epochs = EpochVector::fromArray($pgVector);

        // Monotonic bump prevents out-of-order downgrade
        $this->cache->seedEpochsMonotonic(self::ACCOUNT_ID, self::ACTOR_ID, $epochs);
        $afterLowerBump = $this->cache->bumpEpochMonotonic(self::ACCOUNT_ID, 'pol', 1, self::CATALOG_HASH);
        self::assertSame($epochs->policyEpoch, $afterLowerBump);

        $signed = AuthzContextToken::encodeAndSign([
            'account_id' => self::ACCOUNT_ID,
            'company_id' => self::COMPANY_ID,
            'actor_id' => self::ACTOR_ID,
            'active_role_id' => self::ROLE_ID,
            'rev_epoch' => $epochs->revEpoch,
            'policy_epoch' => $epochs->policyEpoch,
            'role_epoch' => $epochs->roleEpoch,
            'app_seat_epoch' => $epochs->appSeatEpoch,
            'catalog_hash' => $epochs->catalogHash,
            'effective_permissions' => ['sales.deal.view'],
            'data_scopes' => ['sales.deal.view' => 'company'],
            'fls_policy_map' => [],
            'visible_company_ids' => [self::COMPANY_ID],
            'org_scope_ltree' => 'root',
            'licensed_slots' => ['plan:base'],
            'read_verticals' => [],
            'write_verticals' => [],
        ], $secretKey);

        self::assertLessThan(1536, $signed->byteLength());
        $storedKey = $this->cache->writeAuthzContext($signed, 300);

        // Positive: 1-RTT Lua EVALSHA_RO read + Ed25519 verify + PG 19 verify_epoch_fence_v1 matched=true
        $hit = $this->cache->readAuthzContext(
            self::ACCOUNT_ID,
            self::COMPANY_ID,
            self::ACTOR_ID,
            self::ROLE_ID,
            $publicKey,
        );
        self::assertNotNull($hit);
        self::assertTrue($hit['epochs']->equals($epochs));

        $fenceOk = $epochRepo->verifyEpochFence(
            self::ACCOUNT_ID,
            self::COMPANY_ID,
            self::ACTOR_ID,
            self::ROLE_ID,
            $hit['epochs']->revEpoch,
            $hit['epochs']->policyEpoch,
            $hit['epochs']->roleEpoch,
            $hit['epochs']->appSeatEpoch,
        );
        self::assertTrue($fenceOk['matched']);

        // Negative 1: PG 19 role_epoch advances before Redis receives post-commit HSET -> matched = false
        $epochRepo->bumpRoleEpoch(self::ACCOUNT_ID, self::ACTOR_ID);
        $fenceStale = $epochRepo->verifyEpochFence(
            self::ACCOUNT_ID,
            self::COMPANY_ID,
            self::ACTOR_ID,
            self::ROLE_ID,
            $hit['epochs']->revEpoch,
            $hit['epochs']->policyEpoch,
            $hit['epochs']->roleEpoch,
            $hit['epochs']->appSeatEpoch,
        );
        self::assertFalse($fenceStale['matched']);
        self::assertSame('role_epoch', $fenceStale['stale_dimension']);

        // Negative 2: Tamper 1 byte in AuthzContextToken -> fail-closed Ed25519 rejection
        $tampered = $signed->toString();
        $tampered[4] = $tampered[4] === 'A' ? 'B' : 'A';
        self::assertNotSame($signed->toString(), $tampered);
        self::assertSame(
            'authz:'.self::ACCOUNT_ID,
            RedisAuthzEpochCache::extractHashTag($storedKey),
        );

        try {
            AuthzContextToken::verifyAndDecode($tampered, $publicKey);
            self::fail('Expected fail-closed Ed25519 rejection on tampered token.');
        } catch (DomainProblem $problem) {
            self::assertSame(401, $problem->httpStatus());
            self::assertSame('access.context_token_invalid', $problem->errorCode);
        }
    }
}
