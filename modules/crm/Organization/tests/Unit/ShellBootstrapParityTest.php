<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Tests\Unit;

use FlexCMS\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransaction;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\Organization\Infrastructure\Panels\CrossCellShellSnapshotLoader;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgConnectionResolver;
use FlexCrm\Modules\Organization\Presentation\Http\Controllers\ShellBootstrapController;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ShellBootstrapParityTest extends TestCase
{
    private const string ACCOUNT_ID = '01960000-0000-7000-8000-000000000042';
    private const string COMPANY_A = '01960000-0000-7000-8000-000000000201';
    private const string ACTOR_ID = '01960000-0000-7000-8000-000000000777';
    private const string ROLE_ID = '01960000-0000-7000-8000-000000000901';

    #[Test]
    public function crossCellSnapshotExposesMessengerFilesFeedAndAiContributionsInUiBootstrapV1(): void
    {
        $snapshotPath = dirname(__DIR__, 5).'/contracts/crm/shell-bootstrap-snapshot.json';
        self::assertFileExists($snapshotPath);

        $loader = new CrossCellShellSnapshotLoader($snapshotPath);
        $loaded = $loader->load();
        self::assertSame(36, $loaded['modulesCount']);

        $controller = new ShellBootstrapController(
            $this->passthroughTransaction(),
            new PgConnectionResolver($this->stubConnection()),
            null,
            $loader,
        );

        $request = Request::create('/api/v1/ui/bootstrap', 'GET', server: ['HTTP_HOST' => 'app.example']);
        $request->attributes->set(AccessProof::REQUEST_ATTRIBUTE, $this->makeProof([]));
        $request->attributes->set('flexcrm.tenant_route_meta', [
            'companies' => [(object) ['company_id' => self::COMPANY_A, 'name' => 'Co A', 'is_primary' => true]],
            'account_slug' => 'tenant-u',
        ]);

        $response = $controller($request);
        self::assertSame(200, $response->getStatusCode());

        /** @var array<string, mixed> $data */
        $data = $response->getData(true);
        self::assertSame('ui-bootstrap/v1', $data['schema_version']);
        self::assertArrayHasKey('tenant', $data);
        self::assertArrayHasKey('context', $data);
        self::assertArrayHasKey('navigation', $data);
        self::assertArrayHasKey('topbar_actions', $data);
        self::assertSame('/messenger/chats', $data['navigation']['default_route']);

        $routes = [];
        $collectRoutes = static function (array $entries) use (&$collectRoutes, &$routes): void {
            foreach ($entries as $entry) {
                self::assertIsString($entry['id']);
                self::assertContains($entry['type'], ['item', 'group']);
                self::assertIsString($entry['title']);
                if (isset($entry['route']) && is_string($entry['route'])) {
                    $routes[] = $entry['route'];
                }
                if (isset($entry['children']) && is_array($entry['children'])) {
                    $collectRoutes($entry['children']);
                }
            }
        };
        $collectRoutes($data['navigation']['sidebar']);

        // Cross-cell contributions from messenger, files, feed, and ai are all visible from crm.
        self::assertContains('/messenger/chats', $routes);
        self::assertContains('/drive/files', $routes);
        self::assertContains('/feed/all', $routes);
        self::assertContains('/ai/assistant', $routes);

        // No duplicate routes after projection.
        self::assertSame(count($routes), count(array_unique($routes)));
    }

    #[Test]
    public function permissionGatedCrossCellPlacementRespectsAccessProofAndUpdatesCapabilitiesHash(): void
    {
        $tmpFile = sys_get_temp_dir().'/flexcrm-shell-snap-'.bin2hex(random_bytes(6)).'.json';
        file_put_contents($tmpFile, json_encode([
            'schema_version' => 'ui-bootstrap/v1',
            'modules_count' => 1,
            'placements' => [
                [
                    'placementId' => 'ai.nav.restricted',
                    'appSlug' => 'ai',
                    'slot' => 'left_nav_apps',
                    'surfaceMode' => 'native_vue',
                    'title' => 'AI Studio',
                    'entrypoint' => '/ai/studio',
                    'requiredAppSlot' => null,
                    'requiredPermission' => 'ai.studio.access',
                    'targetEntityTypes' => [],
                    'sortOrder' => 90,
                ],
            ],
            'navigation' => ['groups' => [], 'items' => []],
        ], JSON_THROW_ON_ERROR));

        try {
            $loader = new CrossCellShellSnapshotLoader($tmpFile);
            $controller = new ShellBootstrapController(
                $this->passthroughTransaction(),
                new PgConnectionResolver($this->stubConnection()),
                null,
                $loader,
            );

            $runWith = function (array $perms) use ($controller): array {
                $req = Request::create('/api/v1/ui/bootstrap', 'GET', server: ['HTTP_HOST' => 'app.example']);
                $req->attributes->set(AccessProof::REQUEST_ATTRIBUTE, $this->makeProof($perms));
                $req->attributes->set('flexcrm.tenant_route_meta', [
                    'companies' => [(object) ['company_id' => self::COMPANY_A, 'name' => 'Co A', 'is_primary' => true]],
                    'account_slug' => 'tenant-u',
                ]);
                /** @var array<string, mixed> $decoded */
                $decoded = $controller($req)->getData(true);

                return $decoded;
            };

            $denied = $runWith([]);
            $allowed = $runWith(['ai.studio.access']);

            self::assertNotContains('ai-nav-restricted', array_column($denied['navigation']['sidebar'], 'id'));
            self::assertContains('ai-nav-restricted', array_column($allowed['navigation']['sidebar'], 'id'));
            self::assertNotSame(
                $denied['context']['ui_capabilities_hash'],
                $allowed['context']['ui_capabilities_hash'],
            );
        } finally {
            @unlink($tmpFile);
        }
    }

    private function passthroughTransaction(): OrgTransaction
    {
        return new class implements OrgTransaction {
            public function run(callable $fn): mixed { return $fn(); }
            public function isActive(): bool { return true; }
            public function afterCommit(callable $fn): void {}
            public function scope(): ScopeContext { throw new \LogicException('Not used'); }
            public function acquireAdvisoryXactLock(string $lockKey): bool { return true; }
        };
    }

    private function stubConnection(): Connection
    {
        $userRow = (object) [
            'id' => self::ACTOR_ID,
            'email' => 'user@example.test',
            'full_name' => 'Test User',
            'locale' => 'ru-RU',
            'timezone' => 'Europe/Moscow',
        ];
        $usersQuery = $this->createStub(Builder::class);
        $usersQuery->method('where')->willReturnSelf();
        $usersQuery->method('whereNull')->willReturnSelf();
        $usersQuery->method('first')->willReturn($userRow);

        $rolesQuery = $this->createStub(Builder::class);
        $rolesQuery->method('join')->willReturnSelf();
        $rolesQuery->method('where')->willReturnSelf();
        $rolesQuery->method('whereNull')->willReturnSelf();
        $rolesQuery->method('whereRaw')->willReturnSelf();
        $rolesQuery->method('orderByDesc')->willReturnSelf();
        $rolesQuery->method('orderBy')->willReturnSelf();
        $rolesQuery->method('get')->willReturn(collect([
            (object) ['role_id' => self::ROLE_ID, 'code' => 'manager', 'name' => 'Менеджер'],
        ]));

        $conn = $this->createStub(Connection::class);
        $conn->method('table')->willReturnCallback(
            static fn (string $table): Builder => str_contains($table, 'org_users') ? $usersQuery : $rolesQuery,
        );

        return $conn;
    }

    /** @param list<string> $permissions */
    private function makeProof(array $permissions): AccessProof
    {
        return new readonly class(self::ACCOUNT_ID, self::COMPANY_A, self::ACTOR_ID, self::ROLE_ID, $permissions) implements AccessProof {
            /** @param list<string> $permissions */
            public function __construct(
                private string $accountId,
                private string $companyId,
                private string $actorId,
                private string $roleId,
                private array $permissions,
            ) {}

            public function allows(string $capability): bool { return in_array($capability, $this->permissions, true); }
            public function accountId(): string { return $this->accountId; }
            public function companyId(): string { return $this->companyId; }
            public function actorId(): string { return $this->actorId; }
            public function roleId(): string { return $this->roleId; }
            public function principalType(): string { return 'user'; }
            public function principalId(): string { return $this->actorId; }
            public function accessEpoch(): int { return 1; }
            public function policyEpoch(): int { return 1; }
            public function orgEpoch(): int { return 1; }
            public function effectivePermissions(): array { return $this->permissions; }
            public function tokenAbilities(): array { return []; }
            public function sessionEpoch(): int { return 1; }
            public function roleRevision(): int { return 1; }
            public function sessionKey(): ?string { return null; }
            public function assignableRoleIds(): array { return []; }
        };
    }
}
