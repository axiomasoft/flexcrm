<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Tests\Unit;

use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\ActorRef;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use AzGuard\Kernel\Identity\TenantRef;
use FlexChassis\Kernel\Database\TransactionState;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Testing\ContractDouble;
use FlexChassis\Wire\Testing\DoubleServer;
use FlexChassis\Wire\Testing\FaultMode;
use FlexChassis\Wire\Tests\Support\WireFixture;
use FlexChassis\Wire\WireOperation;
use FlexCrm\Modules\Access\Domain\Contracts\EpochFenceRepository;
use FlexCrm\Modules\Access\Domain\ValueObjects\AuthzContextToken;
use FlexCrm\Modules\Access\Domain\ValueObjects\EpochVector;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\FlexCrmAccessContext;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\FourEpochCacheKeySaltProvider;
use Illuminate\Contracts\Container\Container;
use FlexCrm\Modules\Access\Infrastructure\Cache\RedisAuthzEpochCache;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Redis\Connections\Connection;
use PDO;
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

        // Live WireClient::call() path invokes POST /internal/v1/crm/access/evaluate-batch and returns decoded result
        $fixture = new WireFixture();
        $operation = RedisAuthzEpochCache::evaluateBatchWireOperation();
        $transport = new ContractDouble(new DoubleServer($fixture->protocol(), $operation));
        $wireClient = new WireClient($fixture->protocol(WireFixture::CALLER_CELL), $transport, static fn (): array => []);
        $cacheWithWireClient = new RedisAuthzEpochCache(
            redis: $failingRedis,
            wireClient: $wireClient,
            wireContextResolver: static fn (): \FlexChassis\Wire\Signing\WireContext => $fixture->context([
                'account_id' => self::ACCOUNT_ID,
                'actor_id' => self::ACTOR_ID,
            ]),
        );

        $wireResult = $cacheWithWireClient->resolveOrEvaluateBatchFallback(
            self::ACCOUNT_ID,
            self::COMPANY_ID,
            self::ACTOR_ID,
            self::ROLE_ID,
            $publicKey,
            [['ref_id' => 'c1', 'permission' => 'sales.deal.view']],
        );
        self::assertSame('wire_fallback', $wireResult['source']);
        self::assertCount(1, $transport->calls);
        self::assertSame(RedisAuthzEpochCache::WIRE_EVALUATE_BATCH_PATH, $transport->calls[0]['request']->path);

        // When WireClient receives 503 Unavailable -> fail closed with 503 access.authority_unavailable
        $unavailableTransport = new ContractDouble(new DoubleServer($fixture->protocol(), $operation), FaultMode::Unavailable);
        $unavailableWireClient = new WireClient($fixture->protocol(WireFixture::CALLER_CELL), $unavailableTransport, static fn (): array => []);
        $cacheWithFailingWire = new RedisAuthzEpochCache(
            redis: $failingRedis,
            wireClient: $unavailableWireClient,
            wireContextResolver: static fn (): \FlexChassis\Wire\Signing\WireContext => $fixture->context(),
        );
        try {
            $cacheWithFailingWire->resolveOrEvaluateBatchFallback(
                self::ACCOUNT_ID,
                self::COMPANY_ID,
                self::ACTOR_ID,
                self::ROLE_ID,
                $publicKey,
                [['ref_id' => 'c1', 'permission' => 'sales.deal.view']],
            );
            self::fail('Expected 503 access.authority_unavailable when WireClient returns NotApplied.');
        } catch (DomainProblem $problem) {
            self::assertSame(503, $problem->httpStatus());
            self::assertSame('access.authority_unavailable', $problem->errorCode);
        }

        // S04: closure fallback inside open transaction must also refuse and throw 503 access.authority_unavailable
        $openTxConn = $this->createMock(ConnectionInterface::class);
        $openTxConn->method('transactionLevel')->willReturn(1);
        $openTxWire = new WireClient($fixture->protocol(WireFixture::CALLER_CELL), $transport, static fn (): array => [$openTxConn]);
        $closureCalled = false;
        $cacheInTx = new RedisAuthzEpochCache(
            redis: $failingRedis,
            wireClient: $openTxWire,
            wireEvaluateBatchFallback: static function () use (&$closureCalled): array {
                $closureCalled = true;

                return [];
            },
        );
        try {
            $cacheInTx->resolveOrEvaluateBatchFallback(
                self::ACCOUNT_ID,
                self::COMPANY_ID,
                self::ACTOR_ID,
                self::ROLE_ID,
                $publicKey,
                [['ref_id' => 'c1', 'permission' => 'sales.deal.view']],
            );
            self::fail('Expected S04 refusal before closure fallback inside open transaction.');
        } catch (DomainProblem $problem) {
            self::assertSame(503, $problem->httpStatus());
            self::assertSame('access.authority_unavailable', $problem->errorCode);
            self::assertFalse($closureCalled);
        }
    }

    public function test_missing_epoch_vector_denies_instead_of_salting_epoch_one(): void
    {
        $epochs = $this->createMock(EpochFenceRepository::class);
        $epochs->method('readVector')->willReturn(null);
        $context = $this->evaluationContext();

        foreach ([$this->accessContextProvider($epochs, []), new FourEpochCacheKeySaltProvider(epochs: $epochs)] as $provider) {
            try {
                $provider->saltDimensions($context);
                self::fail('Expected a missing epoch vector to deny.');
            } catch (DomainProblem $problem) {
                self::assertSame(403, $problem->httpStatus());
                self::assertSame('access.epoch_fence_missing', $problem->errorCode);
            }
        }
    }

    public function test_stored_epoch_one_is_used_as_the_cache_salt(): void
    {
        $epochs = $this->createMock(EpochFenceRepository::class);
        $epochs->method('readVector')->willReturn([
            'rev_epoch' => 1,
            'policy_epoch' => 1,
            'role_epoch' => 1,
            'app_seat_epoch' => 1,
            'catalog_hash' => self::CATALOG_HASH,
        ]);
        $context = $this->evaluationContext();
        $expected = [
            'acc' => self::ACCOUNT_ID,
            'cmp' => self::COMPANY_ID,
            'role' => self::ROLE_ID,
            'rev' => '1',
            'pol' => '1',
            'rol' => '1',
            'seat' => '1',
        ];

        self::assertSame($expected, $this->accessContextProvider($epochs, [
            'rev_epoch' => 9,
            'access_epoch' => 9,
            'policy_epoch' => 9,
            'session_epoch' => 9,
            'role_revision' => 9,
            'app_seat_epoch' => 9,
        ])->saltDimensions($context));
        $evaluationExpected = $expected;
        $evaluationExpected['role'] = '';
        self::assertSame($evaluationExpected, (new FourEpochCacheKeySaltProvider(epochs: $epochs))->saltDimensions($context));
    }

    /**
     * @param array<string, int> $snapshot
     */
    private function accessContextProvider(EpochFenceRepository $epochs, array $snapshot): FourEpochCacheKeySaltProvider
    {
        $accountId = self::ACCOUNT_ID;
        $companyId = self::COMPANY_ID;
        $actorId = self::ACTOR_ID;
        $roleId = self::ROLE_ID;
        $host = new class($accountId, $companyId, $actorId, $roleId, $snapshot) {
            /**
             * @param array<string, int> $snapshot
             */
            public function __construct(
                private string $accountId,
                private string $companyId,
                private string $actorId,
                private string $roleId,
                private array $snapshot,
            ) {}

            /** @return array{account_id: string, company_id: string, actor_id: string, active_role_id: string} */
            public function claims(): array
            {
                return [
                    'account_id' => $this->accountId,
                    'company_id' => $this->companyId,
                    'actor_id' => $this->actorId,
                    'active_role_id' => $this->roleId,
                ];
            }

            /** @return array<string, int> */
            public function snapshot(): array
            {
                return $this->snapshot;
            }
        };

        $app = $this->createMock(Container::class);
        $app->method('bound')->willReturnCallback(
            static fn (string $abstract): bool => $abstract === FlexCrmAccessContext::class,
        );
        $app->method('make')->willReturn($host);

        return new FourEpochCacheKeySaltProvider(app: $app, epochs: $epochs);
    }

    private function evaluationContext(): EvaluationContext
    {
        $scope = AccessScope::in(
            TenantRef::of('account', self::ACCOUNT_ID),
            AssignmentScopeRef::of('company', self::COMPANY_ID),
        );
        $context = $this->createMock(EvaluationContext::class);
        $context->method('scope')->willReturn($scope);
        $context->method('actor')->willReturn(ActorRef::of('user', self::ACTOR_ID));
        $context->method('role')->willReturn(null);

        return $context;
    }
}
