<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tests;

use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Runtime\Bootstrap\CellRuntimeBindings;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Runtime\Tenancy\CellProcessScope;
use FlexChassis\Runtime\Tenancy\ScopeBindingValidator;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Application;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class CellProcessScopeTest extends TestCase
{
    private const string ACCOUNT_ID = '0194f3a0-0002-7000-8000-000000000003';
    private const string SCOPE_ID = '0194f3a0-0004-7000-8000-000000000005';

    /** @var array<string, string|false> */
    private array $previousEnv = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([
            'TEST_CELL_ACCOUNT_ID' => self::ACCOUNT_ID,
            'TEST_CELL_TENANT_INCARNATION' => 'inc-1',
            'TEST_CELL_TENANT_RESOURCE_REF' => 'res-1',
            'TEST_CELL_TENANT_RECOVERY_GENERATION' => 'gen-1',
        ] as $name => $value) {
            $this->previousEnv[$name] = getenv($name);
            putenv($name.'='.$value);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->previousEnv as $name => $value) {
            putenv($value === false ? $name : $name.'='.$value);
        }
        parent::tearDown();
    }

    public function testResolveValidatesAndReturnsWorkerScopeThroughNeutralValidator(): void
    {
        $app = new Application(sys_get_temp_dir());
        $app->instance('redis', $this->createStub(RedisFactory::class));
        $db = $this->createStub(DatabaseManager::class);
        $app->instance(ConnectionHygiene::class, new ConnectionHygiene($db));
        $app->instance(DatabaseManager::class, $db);

        CellRuntimeBindings::register(
            $app,
            cell: 'alpha',
            peers: ['beta' => 'https://beta.internal'],
            secretsDir: '/run/secrets/alpha',
            gucPrefix: 'cell',
            scopeGucNoun: 'scope',
            searchPath: ['alpha', 'ext', 'pg_temp'],
            envPrefix: 'TEST_CELL_',
            assertScopeBound: ScopeBindingValidator::forCell('cell', 'scope', ['alpha', 'ext', 'pg_temp']),
        );

        $scope = $app->make(CellProcessScope::class)->resolve(self::SCOPE_ID);
        self::assertSame(self::ACCOUNT_ID, $scope->accountId);
        self::assertSame(self::SCOPE_ID, $scope->scopeId);
        self::assertSame(ScopeMode::System, $scope->scopeMode);
        self::assertTrue($scope->verifyBinding);
        self::assertSame('gen-1', $scope->binding?->recoveryGeneration);
    }

    public function testResolveRejectsInvalidAccountOrScopeBinding(): void
    {
        $scope = new CellProcessScope(
            gucPrefix: 'cell',
            searchPath: ['alpha', 'pg_temp'],
            scopeGucNoun: 'scope',
            envPrefix: 'TEST_CELL_',
            assertBound: ScopeBindingValidator::forCell('cell', 'scope', ['alpha', 'pg_temp']),
        );

        putenv('TEST_CELL_ACCOUNT_ID=not-a-uuid');
        try {
            $scope->resolve(self::SCOPE_ID);
            self::fail('Expected invalid account binding to be rejected.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('Cell process scope requires a verified tenant and scope binding.', $error->getMessage());
        }

        putenv('TEST_CELL_ACCOUNT_ID='.self::ACCOUNT_ID);
        $this->expectException(InvalidArgumentException::class);
        $scope->resolve('invalid-scope-id');
    }

    public function testNeutralValidatorRejectsMismatchedPrefixOrUnverifiedBinding(): void
    {
        $validator = ScopeBindingValidator::forCell('cell', 'scope', ['alpha', 'pg_temp']);

        $unverified = new ScopeContext(
            gucPrefix: 'cell',
            accountId: self::ACCOUNT_ID,
            incarnation: 'inc-1',
            scopeId: self::SCOPE_ID,
            scopeMode: ScopeMode::System,
            visibleScopeIds: [],
            actorId: null,
            activeRoleId: null,
            searchPath: SchemaSearchPath::from(['alpha', 'pg_temp']),
            scopeGucNoun: 'scope',
            binding: null,
            verifyBinding: false,
        );

        try {
            $validator($unverified);
            self::fail('Expected unverified scope binding to be rejected.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $wrongPrefix = new ScopeContext(
            gucPrefix: 'other',
            accountId: self::ACCOUNT_ID,
            incarnation: 'inc-1',
            scopeId: self::SCOPE_ID,
            scopeMode: ScopeMode::System,
            visibleScopeIds: [],
            actorId: null,
            activeRoleId: null,
            searchPath: SchemaSearchPath::from(['alpha', 'pg_temp']),
            scopeGucNoun: 'scope',
            binding: new TenantBindingExpectation('res-1', 'inc-1', 'gen-1'),
        );

        $this->expectException(InvalidArgumentException::class);
        $validator($wrongPrefix);
    }
}
