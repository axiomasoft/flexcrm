<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Tests;

use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\Spreadsheets\Application\Token\SheetEntitlementReader;
use FlexCrm\Modules\Spreadsheets\Application\Token\TariffEntitlementRestriction;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetPermissionFence;
use FlexCrm\Modules\Spreadsheets\Domain\Problems\SpreadsheetsProblems;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\IdleTransaction;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories\SheetTenantTransactions;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Runtime\OutsideDatabaseTransaction;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Runtime\RequireSheetsEntitlement;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Runtime\SheetsRealtimeAdmission;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Runtime\SheetsRoomCredentials;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use PDO;
use PHPUnit\Framework\TestCase;
use Vaulter\Collaboration\CollaborationCall;
use Vaulter\Collaboration\CollaborationCallResolver;
use Vaulter\Collaboration\Configuration\CollaborationOptions;
use Vaulter\Collaboration\Revocation\PermissionVersions;
use Vaulter\Collaboration\RoomTokens;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Sheets\Realtime\AppendWorkbookMutation;
use Vaulter\Sheets\Realtime\WorkbookRealtimeController;
use Vaulter\Sheets\Realtime\WorkbookRoomDriver;
use Vaulter\Sheets\Realtime\WorkbookRoomSession;
use Vaulter\ValueObjects\Access\ActorRef;

final class SheetsRealtimeRevokeAndTariffGateTest extends TestCase
{
    public function testDisabledTariffIsRejectedWithoutAnyRoleBasedExemption(): void
    {
        $actorAccount = '018f6543-7b11-7b58-a32e-45c5e1b4f51d';
        $gate = $this->createMock(TariffGatePort::class);
        $gate->expects(self::once())->method('hasFeature')->with($actorAccount, 'vaulter.sheets')->willReturn(false);
        $signed = $this->createMock(SheetEntitlementReader::class);
        $signed->expects(self::never())->method('allows');

        try {
            (new TariffEntitlementRestriction($signed, $gate))->requireFeature($actorAccount);
            self::fail('The account has no Sheets entitlement.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('tariff_feature_disabled', $problem->legacyV1Code());
        }
    }

    public function testCredentialsBindSealedFilesScopeAndDetectTampering(): void
    {
        [$credentials, $token, $scope] = $this->mintBoundCredential(
            '018f6543-7b11-7b58-a32e-45c5e1b4f51a',
            '018f6543-7b11-7b58-a32e-45c5e1b4f51b',
            '018f6543-7b11-7b58-a32e-45c5e1b4f51c',
            '018f6543-7b11-7b58-a32e-45c5e1b4f51d',
        );

        $verified = $credentials->verify($token);
        self::assertSame($scope->accountId, $verified->scope->accountId);
        self::assertSame($scope->activeRoleId, $verified->scope->activeRoleId);
        self::assertSame('resource-ref', $verified->scope->binding?->resourceRef);
        self::assertSame(['global' => 0, 'drive' => 0, 'node' => 0, 'subject' => 0], $verified->permissions);

        $this->expectException(DomainProblem::class);
        $this->expectExceptionMessage('room_credential_invalid');
        $credentials->verify($token.'tampered');
    }

    public function testHubAdmissionMapsStalePermissionVersionTo403SoRealtimeServerClosesOnlyRevokedPeer(): void
    {
        $company = '018f6543-7b11-7b58-a32e-45c5e1b4f51a';
        $actor = '018f6543-7b11-7b58-a32e-45c5e1b4f51b';
        $drive = '018f6543-7b11-7b58-a32e-45c5e1b4f51c';
        $node = '018f6543-7b11-7b58-a32e-45c5e1b4f51d';
        [$credentials, $token] = $this->mintBoundCredential($company, $actor, $drive, $node);

        $ownerFile = tempnam(sys_get_temp_dir(), 'sheets-owner-');
        self::assertNotFalse($ownerFile);
        $ownerSecret = str_repeat('s', 40);
        file_put_contents($ownerFile, $ownerSecret);

        $this->withOwnerConfig($ownerFile, function () use ($credentials, $token, $ownerSecret): void {
            $primary = new Connection(new PDO('sqlite::memory:'));
            $manager = $this->createStub(DatabaseManager::class);
            $manager->method('connection')->willReturn($primary);
            $manager->method('getConnections')->willReturn(['pgsql' => $primary]);

            $gate = $this->createStub(TariffGatePort::class);
            $gate->method('hasFeature')->willReturn(true);
            $fence = $this->createStub(SheetPermissionFence::class);
            $fence->method('assertCurrent')->willThrowException(SpreadsheetsProblems::fromCode('STALE_PERMISSION_VERSION', 409));
            $tx = new SheetTenantTransactions($manager, static fn (Connection $c, ScopeContext $s, \Closure $w) => $c->transaction(fn () => $w($c)), new TenantSqlGuard());

            $admission = new SheetsRealtimeAdmission(
                new Container(),
                $credentials,
                new TariffEntitlementRestriction($this->createStub(SheetEntitlementReader::class), $gate),
                $fence,
                $tx,
                new OutsideDatabaseTransaction($manager),
                new DatabaseOptions(connection: 'pgsql'),
            );

            $request = Request::create('/api/v1/sheets/realtime/owner/read', 'POST', server: [
                'HTTP_AUTHORIZATION' => 'Bearer '.$token,
                'HTTP_X_VAULTER_SHEETS_OWNER' => $ownerSecret,
            ]);
            $route = (new Route('POST', 'api/v1/sheets/realtime/owner/{action}', static fn () => new JsonResponse([])))
                ->name('vaulter.sheets.realtime.owner.call');
            $route->bind($request);
            $request->setRouteResolver(static fn () => $route);

            $response = $admission->handle($request, static fn () => self::fail('Revoked peer must not reach owner handler.'));
            self::assertSame(403, $response->getStatusCode());
            self::assertSame('STALE_PERMISSION_VERSION', json_decode((string) $response->getContent(), true)['code']);
        });
        @unlink($ownerFile);
    }

    public function testHubAppendAdmissionRunsSidecarCalculationOutsideTxWhileScopingDatabaseTransactions(): void
    {
        $company = '018f6543-7b11-7b58-a32e-45c5e1b4f51a';
        $actor = '018f6543-7b11-7b58-a32e-45c5e1b4f51b';
        $drive = '018f6543-7b11-7b58-a32e-45c5e1b4f51c';
        $node = '018f6543-7b11-7b58-a32e-45c5e1b4f51d';
        [$credentials, $token] = $this->mintBoundCredential($company, $actor, $drive, $node);

        $ownerFile = tempnam(sys_get_temp_dir(), 'sheets-owner-');
        self::assertNotFalse($ownerFile);
        $ownerSecret = str_repeat('k', 40);
        file_put_contents($ownerFile, $ownerSecret);

        $this->withOwnerConfig($ownerFile, function () use ($credentials, $token, $ownerSecret): void {
            $primary = new Connection(new PDO('sqlite::memory:'));
            $manager = $this->createStub(DatabaseManager::class);
            $manager->method('connection')->willReturn($primary);
            $manager->method('getConnections')->willReturn(['pgsql' => $primary]);
            $idle = new OutsideDatabaseTransaction($manager);

            $gate = $this->createStub(TariffGatePort::class);
            $gate->method('hasFeature')->willReturn(true);
            $fence = $this->createMock(SheetPermissionFence::class);
            $fence->expects(self::exactly(3))->method('assertCurrent');

            $frames = 0;
            $tx = new SheetTenantTransactions($manager, static function (Connection $c, ScopeContext $s, \Closure $w) use (&$frames) {
                $frames++;

                return $c->transaction(fn () => $w($c));
            }, new TenantSqlGuard());
            $container = new Container();
            $options = new DatabaseOptions(connection: 'pgsql');
            $primaryDb = new VaulterDatabase($options, $manager, $container);
            $container->instance(VaulterDatabase::class, $primaryDb);
            $container->bind(WorkbookRoomSession::class, static fn () => new class($primary) {
                public function __construct(private Connection $primary) {}
                public function context(CollaborationCall $call): string
                {
                    TestCase::assertSame(1, $this->primary->transactionLevel());

                    return $call->ref->nodeId;
                }
            });
            $container->bind(AppendWorkbookMutation::class, static function (Container $app, array $parameters) use ($primary, $primaryDb, $idle) {
                self::assertSame($primaryDb, $app->make(VaulterDatabase::class));
                self::assertNotSame($primaryDb, $parameters['database']);

                return new class($parameters['database'], $primary, $idle) {
                    public function __construct(
                        private VaulterDatabase $database,
                        private Connection $primary,
                        private IdleTransaction $idle,
                    ) {}

                    /** @return array{ok: true} */
                    public function execute(string $context, string $node): array
                    {
                        TestCase::assertSame($node, $context);
                        for ($i = 0; $i < 2; $i++) {
                            $this->idle->assertIdle();
                            $this->database->connection()->transaction(function (): void {
                                TestCase::assertSame(1, $this->primary->transactionLevel());
                                $history = iterator_to_array($this->database->connection()->cursor('SELECT 9 AS version'));
                                TestCase::assertSame(9, $history[0]->version);
                            });
                        }
                        $this->idle->assertIdle();

                        return ['ok' => true];
                    }
                };
            });
            $container->bind(WorkbookRealtimeController::class, static fn () => new class {
                public function ready(Request $request): JsonResponse
                {
                    TestCase::assertNull($request->user());
                    TestCase::assertFalse($request->attributes->has(ScopeContext::class));

                    return new JsonResponse(['protocol' => WorkbookRoomDriver::VERSION]);
                }
            });

            $admission = new SheetsRealtimeAdmission(
                $container,
                $credentials,
                new TariffEntitlementRestriction($this->createStub(SheetEntitlementReader::class), $gate),
                $fence,
                $tx,
                $idle,
                $options,
            );

            $ready = Request::create('/api/v1/sheets/realtime/owner/ready', 'POST');
            $readyRoute = (new Route('POST', 'api/v1/sheets/realtime/owner/ready', static fn () => new JsonResponse([])))
                ->name('vaulter.sheets.realtime.owner.ready');
            $ready->setRouteResolver(static fn () => $readyRoute);
            $browserMiddleware = static fn () => self::fail('Signed owner calls must bypass browser middleware.');
            self::assertSame(401, $admission->handle($ready, $browserMiddleware)->getStatusCode());
            $ready->headers->set('X-Vaulter-Sheets-Owner', $ownerSecret);
            self::assertSame(200, $admission->handle($ready, $browserMiddleware)->getStatusCode());

            $room = $credentials->verify($token)->call;
            $request = Request::create('/api/v1/sheets/realtime/owner/append', 'POST', server: [
                'HTTP_AUTHORIZATION' => 'Bearer '.$token,
                'HTTP_X_VAULTER_SHEETS_OWNER' => $ownerSecret,
            ], content: json_encode([
                'room' => $room->room, 'owner_id' => $room->principal->id, 'owner_fence' => 1, 'base_seq' => 0,
                'if_match' => '"1.0"',
                'intent' => [
                    'command_id' => 'test-append', 'expected_generation' => 1, 'policy' => 'exact_base',
                    'commands' => [['kind' => 'set_number', 'sheet_id' => 'sheet', 'row' => 1, 'column' => 1, 'value' => 9, 'expected' => null]],
                ],
            ], JSON_THROW_ON_ERROR));
            $route = (new Route('POST', 'api/v1/sheets/realtime/owner/{action}', static fn () => new JsonResponse([])))
                ->name('vaulter.sheets.realtime.owner.call');
            $route->bind($request);
            $request->setRouteResolver(static fn () => $route);

            $response = $admission->handle($request, $browserMiddleware);
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            self::assertSame(3, $frames);
            self::assertSame($primaryDb, $container->make(VaulterDatabase::class));
            self::assertFalse($request->attributes->has(ScopeContext::class));
            self::assertFalse($request->attributes->has(SheetsRealtimeAdmission::VERIFIED_REALTIME_SCOPE));
        });
        @unlink($ownerFile);
    }

    public function testLegacyCommitRouteIsRejectedWith409(): void
    {
        $request = Request::create('/api/vaulter-sheets/v1/workbooks/node/commit', 'POST');
        $route = (new Route('POST', 'api/vaulter-sheets/v1/workbooks/{node}/commit', static fn () => new JsonResponse([])))
            ->name('vaulter.sheets.v1.commit');
        $route->bind($request);
        $request->setRouteResolver(static fn () => $route);

        $user = new class extends \Illuminate\Foundation\Auth\User {
            public function getAuthIdentifier() { return 'u1'; }
        };
        $request->setUserResolver(static fn () => $user);
        $request->attributes->set(ScopeContext::class, new ScopeContext(
            gucPrefix: 'flexcrm',
            accountId: '018f6543-7b11-7b58-a32e-45c5e1b4f51e',
            incarnation: 'inc-1',
            scopeId: '018f6543-7b11-7b58-a32e-45c5e1b4f51a',
            scopeMode: ScopeMode::Scoped,
            visibleScopeIds: ['018f6543-7b11-7b58-a32e-45c5e1b4f51a'],
            actorId: 'u1',
            activeRoleId: '018f6543-7b11-7b58-a32e-45c5e1b4f51f',
            searchPath: SchemaSearchPath::from(['files']),
            scopeGucNoun: 'company',
            binding: new TenantBindingExpectation('res', 'inc-1', 'rec'),
        ));

        $gate = $this->createStub(TariffGatePort::class);
        $gate->method('hasFeature')->willReturn(true);
        $idle = new class implements IdleTransaction {
            public function assertIdle(): void {}
        };
        $middleware = new RequireSheetsEntitlement(
            new TariffEntitlementRestriction($this->createStub(SheetEntitlementReader::class), $gate),
            $idle,
        );

        $response = $middleware->handle($request, static fn () => self::fail('Legacy commit route must be blocked.'));
        self::assertSame(409, $response->getStatusCode());
        self::assertSame('use_fenced_commands_route', json_decode((string) $response->getContent(), true)['code']);
    }

    /** @return array{SheetsRoomCredentials, string, ScopeContext} */
    private function mintBoundCredential(string $company, string $actor, string $drive, string $node): array
    {
        $signingKey = str_repeat('a', 64);
        $options = CollaborationOptions::fromArray([
            'hub' => [
                'url' => 'wss://collab.flexcrm.local',
                'jwt_keys' => ['k1' => $signingKey],
                'jwt_active_kid' => 'k1',
                'issuer' => 'flexcrm-test',
                'webhook_secret' => str_repeat('b', 40),
                'token_ttl' => 300,
            ],
        ]);
        $database = new \Illuminate\Database\SQLiteConnection(new PDO('sqlite::memory:'));
        $database->statement('CREATE TABLE v_collaboration_permission_versions (scope_key TEXT, version INTEGER)');
        $manager = $this->createStub(DatabaseManager::class);
        $manager->method('connection')->willReturn($database);
        $tables = new DatabaseOptions(tablePrefix: 'v_');
        $versions = new PermissionVersions(new VaulterDatabase($tables, $manager, new Container()), $tables);
        $tokens = new RoomTokens($options, $versions, new CollaborationCallResolver($options));
        $encrypter = new Encrypter(str_repeat('c', 32), 'AES-256-CBC');
        $credentials = new SheetsRoomCredentials($options, $tokens, $encrypter);

        $scope = new ScopeContext(
            gucPrefix: 'flexcrm',
            accountId: '018f6543-7b11-7b58-a32e-45c5e1b4f51e',
            incarnation: 'inc-1',
            scopeId: $company,
            scopeMode: ScopeMode::Scoped,
            visibleScopeIds: [$company],
            actorId: $actor,
            activeRoleId: '018f6543-7b11-7b58-a32e-45c5e1b4f51f',
            searchPath: SchemaSearchPath::from(['files', 'ext']),
            activeRoleSlug: 'admin',
            scopeGucNoun: 'company',
            binding: new TenantBindingExpectation('resource-ref', 'inc-1', 'rec-gen'),
        );
        $minted = $tokens->mint(
            principal: new ActorRef('org_user', $actor),
            documentId: $node,
            driveId: $drive,
            tenant: $company,
            generation: 1,
            schemaVersion: 2,
            writable: true,
            protocol: WorkbookRoomDriver::VERSION,
            stateFormat: 'sheets-update-v1',
            notAfter: time() + 300,
            profile: 'strict',
        );

        return [$credentials, $credentials->bindScope($minted['token'], $scope), $scope];
    }

    private function withOwnerConfig(string $ownerFile, \Closure $fn): void
    {
        $prevContainer = Container::getInstance();
        $app = new Container();
        $app->instance('config', new class($ownerFile) {
            public function __construct(private string $file) {}
            public function get(string $key, mixed $default = null): mixed
            {
                return $key === 'vaulter-sheets.realtime.owner_token_file' ? $this->file : $default;
            }
        });
        Container::setInstance($app);
        try {
            $fn();
        } finally {
            Container::setInstance($prevContainer);
        }
    }
}
