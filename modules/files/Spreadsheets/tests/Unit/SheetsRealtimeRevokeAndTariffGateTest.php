<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Tests;

use FlexChassis\Kernel\Ports\TariffGatePort;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\Spreadsheets\Application\Token\SheetEntitlementReader;
use FlexCrm\Modules\Spreadsheets\Application\Token\TariffEntitlementRestriction;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetPermissionFence;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\IdleTransactionPort;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\SpreadsheetProblem;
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
use Vaulter\Collaboration\CollaborationCallResolver;
use Vaulter\Collaboration\Configuration\CollaborationOptions;
use Vaulter\Collaboration\Revocation\PermissionVersions;
use Vaulter\Collaboration\RoomTokens;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Sheets\Realtime\WorkbookRoomDriver;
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
        } catch (SpreadsheetProblem $problem) {
            self::assertSame(403, $problem->status);
            self::assertSame('tariff_feature_disabled', $problem->problem);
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

        $this->expectException(SpreadsheetProblem::class);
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

        $previousConfig = $GLOBALS['_test_config_owner_file'] ?? null;
        $this->withOwnerConfig($ownerFile, function () use ($credentials, $token, $ownerSecret): void {
            $primary = new Connection(new PDO('sqlite::memory:'));
            $manager = $this->createStub(DatabaseManager::class);
            $manager->method('connection')->willReturn($primary);
            $manager->method('getConnections')->willReturn(['pgsql' => $primary]);

            $gate = $this->createStub(TariffGatePort::class);
            $gate->method('hasFeature')->willReturn(true);
            $fence = $this->createStub(SheetPermissionFence::class);
            $fence->method('assertCurrent')->willThrowException(new SpreadsheetProblem('STALE_PERMISSION_VERSION', 409));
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

            $admission = new SheetsRealtimeAdmission(
                $container,
                $credentials,
                new TariffEntitlementRestriction($this->createStub(SheetEntitlementReader::class), $gate),
                $fence,
                $tx,
                $idle,
                new DatabaseOptions(connection: 'pgsql'),
            );

            $request = Request::create('/api/v1/sheets/realtime/owner/append', 'POST', server: [
                'HTTP_AUTHORIZATION' => 'Bearer '.$token,
                'HTTP_X_VAULTER_SHEETS_OWNER' => $ownerSecret,
            ]);
            $route = (new Route('POST', 'api/v1/sheets/realtime/owner/{action}', static fn () => new JsonResponse([])))
                ->name('vaulter.sheets.realtime.owner.call');
            $route->bind($request);
            $request->setRouteResolver(static fn () => $route);

            $response = $admission->handle($request, function () use ($container, $primary, $idle): JsonResponse {
                $vdb = $container->make(VaulterDatabase::class);
                // Tx0 executes inside a tenant TX, leaving primary idle for :3100 calculation.
                $vdb->connection()->transaction(static function () use ($primary): void {
                    self::assertSame(1, $primary->transactionLevel());
                });
                $idle->assertIdle();
                // Tx1 executes inside a second tenant TX.
                $vdb->connection()->transaction(static function () use ($primary): void {
                    self::assertSame(1, $primary->transactionLevel());
                });
                $idle->assertIdle();

                return new JsonResponse(['ok' => true]);
            });
            self::assertSame(200, $response->getStatusCode());
            self::assertSame(3, $frames);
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
        $idle = new class implements IdleTransactionPort {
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
        $tokens = new RoomTokens($options);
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
