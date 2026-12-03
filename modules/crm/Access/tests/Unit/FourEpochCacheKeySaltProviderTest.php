<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Tests\Unit;

use AzGuard\Contracts\Authorization\EvaluationContext;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Access\Domain\ValueObjects\AuthzContextToken;
use FlexCrm\Modules\Access\Domain\ValueObjects\EpochVector;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\FourEpochCacheKeySaltProvider;
use FlexCrm\Modules\Access\Infrastructure\Cache\RedisAuthzEpochCache;
use Illuminate\Redis\Connections\Connection;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class FourEpochCacheKeySaltProviderTest extends TestCase
{
    private const string ACCOUNT_ID = '0194f3a0-0001-7000-8000-000000000001';
    private const string COMPANY_ID = '0194f3a0-0002-7000-8000-000000000002';
    private const string ACTOR_ID = '0194f3a0-0003-7000-8000-000000000003';
    private const string ROLE_ID = '0194f3a0-0004-7000-8000-000000000004';
    private const string CATALOG_HASH = 'a1b2c3d4e5f60718';

    public function test_changing_any_epoch_or_active_role_changes_salt_and_redis_key(): void
    {
        $base = new EpochVector(1, 2, 3, 4, self::CATALOG_HASH);
        $ctx = $this->createMock(EvaluationContext::class);

        $saltFor = static function (string $roleId, EpochVector $vector) use ($ctx): array {
            $provider = new FourEpochCacheKeySaltProvider(
                contextResolver: static fn (): array => [
                    'account_id' => self::ACCOUNT_ID,
                    'company_id' => self::COMPANY_ID,
                    'active_role_id' => $roleId,
                    'epochs' => $vector,
                ],
            );

            return $provider->saltDimensions($ctx);
        };

        $baseSalt = $saltFor(self::ROLE_ID, $base);
        self::assertSame([
            'acc' => self::ACCOUNT_ID,
            'cmp' => self::COMPANY_ID,
            'role' => self::ROLE_ID,
            'rev' => '1',
            'pol' => '2',
            'rol' => '3',
            'seat' => '4',
        ], $baseSalt);

        $baseKey = FourEpochCacheKeySaltProvider::permissionSetCacheKey(
            self::ACCOUNT_ID,
            'crm',
            self::ACTOR_ID,
            self::COMPANY_ID,
            self::ROLE_ID,
            $base,
        );

        $variants = [
            'rev' => [self::ROLE_ID, new EpochVector(2, 2, 3, 4, self::CATALOG_HASH)],
            'pol' => [self::ROLE_ID, new EpochVector(1, 3, 3, 4, self::CATALOG_HASH)],
            'rol' => [self::ROLE_ID, new EpochVector(1, 2, 4, 4, self::CATALOG_HASH)],
            'seat' => [self::ROLE_ID, new EpochVector(1, 2, 3, 5, self::CATALOG_HASH)],
            'active_role' => ['0194f3a0-0004-7000-8000-000000000099', $base],
        ];

        foreach ($variants as $dimension => [$roleId, $epochs]) {
            self::assertNotSame($baseSalt, $saltFor($roleId, $epochs), 'Salt must change on '.$dimension);
            $variantKey = FourEpochCacheKeySaltProvider::permissionSetCacheKey(
                self::ACCOUNT_ID,
                'crm',
                self::ACTOR_ID,
                self::COMPANY_ID,
                $roleId,
                $epochs,
            );
            self::assertNotSame($baseKey, $variantKey, 'AzGuard cache key must change on '.$dimension);
        }
    }

    public function test_all_account_redis_keys_colocate_in_single_cluster_hash_tag(): void
    {
        $epochs = new EpochVector(1, 2, 3, 4, self::CATALOG_HASH);
        $expectedTag = 'authz:'.self::ACCOUNT_ID;

        $keys = [
            RedisAuthzEpochCache::epochsHashKey(self::ACCOUNT_ID),
            RedisAuthzEpochCache::contextTokenKey(self::ACCOUNT_ID, self::COMPANY_ID, self::ACTOR_ID, self::ROLE_ID, $epochs),
            RedisAuthzEpochCache::azguardPermissionSetKey(self::ACCOUNT_ID, 'crm', self::ACTOR_ID, self::COMPANY_ID, self::ROLE_ID, $epochs),
        ];

        foreach ($keys as $key) {
            self::assertSame($expectedTag, RedisAuthzEpochCache::extractHashTag($key), 'Hash-tag mismatch for '.$key);
        }
    }

    public function test_signed_ed25519_authz_context_token_is_compact_and_fails_closed_on_tamper(): void
    {
        $keypair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($keypair);
        $publicKey = sodium_crypto_sign_publickey($keypair);

        $token = AuthzContextToken::encodeAndSign([
            'account_id' => self::ACCOUNT_ID,
            'company_id' => self::COMPANY_ID,
            'actor_id' => self::ACTOR_ID,
            'active_role_id' => self::ROLE_ID,
            'rev_epoch' => 1,
            'policy_epoch' => 2,
            'role_epoch' => 3,
            'app_seat_epoch' => 4,
            'catalog_hash' => self::CATALOG_HASH,
            'effective_permissions' => ['sales.deal.view', 'sales.deal.update', 'org.department.view'],
            'data_scopes' => ['sales.deal.view' => 'department_tree', 'sales.deal.update' => 'own'],
            'fls_policy_map' => ['sales.deal.view' => ['margin' => 'masked', 'phone' => 'read_only']],
            'visible_company_ids' => [self::COMPANY_ID],
            'org_scope_ltree' => 'root.sales.west',
            'licensed_slots' => ['plan:base', 'app:crm_pro'],
            'read_verticals' => ['construction'],
            'write_verticals' => ['construction'],
            'issued_at' => 1_765_000_000,
            'expires_at' => 1_765_000_300,
        ], $secretKey);

        self::assertLessThan(1536, $token->byteLength());

        $decoded = AuthzContextToken::verifyAndDecode($token->toString(), $publicKey, 1_765_000_050);
        self::assertSame(self::ACCOUNT_ID, $decoded->accountId);
        self::assertSame('root.sales.west', $decoded->orgScopeLtree);
        self::assertTrue($decoded->hasPermission('sales.deal.view'));
        self::assertTrue($decoded->hasLicensedSlot('app:crm_pro'));

        // Tamper 1 byte in encoded payload -> fail-closed
        $tampered = $token->toString();
        $tampered[5] = $tampered[5] === 'A' ? 'B' : 'A';
        try {
            AuthzContextToken::verifyAndDecode($tampered, $publicKey, 1_765_000_050);
            self::fail('Expected Ed25519 signature rejection on tampered byte.');
        } catch (DomainProblem $problem) {
            self::assertSame(401, $problem->httpStatus());
            self::assertSame('access.context_token_invalid', $problem->errorCode);
        }
    }

    public function test_redis_miss_or_error_never_degrades_to_allow_and_uses_wire_fallback_or_503(): void
    {
        $keypair = sodium_crypto_sign_keypair();
        $publicKey = sodium_crypto_sign_publickey($keypair);

        $failingRedis = $this->createMock(Connection::class);
        $failingRedis->method('command')->willThrowException(new RuntimeException('Redis connection refused'));

        // When Wire fallback succeeds, response comes from wire_fallback
        $fallbackCalled = false;
        $cacheWithFallback = new RedisAuthzEpochCache(
            redis: $failingRedis,
            wireEvaluateBatchFallback: static function (array $payload) use (&$fallbackCalled): array {
                $fallbackCalled = true;

                return ['results' => ['c1' => ['allowed' => true]], 'account_id' => $payload['account_id']];
            },
        );
        $result = $cacheWithFallback->resolveOrEvaluateBatchFallback(
            self::ACCOUNT_ID,
            self::COMPANY_ID,
            self::ACTOR_ID,
            self::ROLE_ID,
            $publicKey,
            [['ref_id' => 'c1', 'permission' => 'sales.deal.view']],
        );
        self::assertTrue($fallbackCalled);
        self::assertSame('wire_fallback', $result['source']);

        // When Wire fallback is absent/unavailable -> 503 access.authority_unavailable (fail-closed)
        $cacheWithoutFallback = new RedisAuthzEpochCache(redis: $failingRedis);
        try {
            $cacheWithoutFallback->resolveOrEvaluateBatchFallback(
                self::ACCOUNT_ID,
                self::COMPANY_ID,
                self::ACTOR_ID,
                self::ROLE_ID,
                $publicKey,
                [['ref_id' => 'c1', 'permission' => 'sales.deal.view']],
            );
            self::fail('Expected 503 access.authority_unavailable when Redis and Wire fail.');
        } catch (DomainProblem $problem) {
            self::assertSame(503, $problem->httpStatus());
            self::assertSame('access.authority_unavailable', $problem->errorCode);
        }
    }
}
