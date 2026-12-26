<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Tests\Unit;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransaction;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\Organization\Contracts\ShellNavigationExtensionPort;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgConnectionResolver;
use FlexCrm\Modules\Organization\Presentation\Http\Controllers\ShellBootstrapController;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ShellBootstrapControllerTest extends TestCase
{
    private const string ACCOUNT_ID = '01960000-0000-7000-8000-000000000042';
    private const string COMPANY_A = '01960000-0000-7000-8000-000000000201';
    private const string COMPANY_B = '01960000-0000-7000-8000-000000000202';
    private const string ACTOR_ID = '01960000-0000-7000-8000-000000000777';
    private const string ROLE_ID = '01960000-0000-7000-8000-000000000901';

    #[Test]
    public function doesNotSubstituteAnotherCompanyNameWhenProofCompanyIsMissingFromMemberships(): void
    {
        $controller = new ShellBootstrapController(
            $this->passthroughTransaction(),
            new PgConnectionResolver($this->stubConnection()),
        );

        $request = Request::create('/api/v1/ui/bootstrap', 'GET', server: ['HTTP_HOST' => 'app.example']);
        $request->attributes->set(AccessProof::REQUEST_ATTRIBUTE, $this->makeProof(self::COMPANY_A));
        $request->attributes->set('flexcrm.tenant_route_meta', [
            'companies' => [
                (object) [
                    'company_id' => self::COMPANY_B,
                    'name' => 'Foreign Visible Co B',
                    'is_primary' => true,
                ],
            ],
            'account_slug' => 'tenant-u',
        ]);

        $response = $controller($request);
        /** @var array<string, mixed> $data */
        $data = $response->getData(true);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(self::COMPANY_A, $data['context']['company_id']);
        self::assertSame('', $data['context']['company_name']);
        self::assertSame('', $data['tenant']['display_name']);
    }

    #[Test]
    public function returnsMatchedCompanyNameWhenProofCompanyExistsInMemberships(): void
    {
        $controller = new ShellBootstrapController(
            $this->passthroughTransaction(),
            new PgConnectionResolver($this->stubConnection()),
        );

        $request = Request::create('/api/v1/ui/bootstrap', 'GET', server: ['HTTP_HOST' => 'app.example']);
        $request->attributes->set(AccessProof::REQUEST_ATTRIBUTE, $this->makeProof(self::COMPANY_A));
        $request->attributes->set('flexcrm.tenant_route_meta', [
            'companies' => [
                (object) [
                    'company_id' => self::COMPANY_B,
                    'name' => 'Company B',
                    'is_primary' => false,
                ],
                (object) [
                    'company_id' => self::COMPANY_A,
                    'name' => 'Confirmed Company A',
                    'is_primary' => true,
                ],
            ],
            'account_slug' => 'tenant-u',
        ]);

        $response = $controller($request);
        /** @var array<string, mixed> $data */
        $data = $response->getData(true);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(self::COMPANY_A, $data['context']['company_id']);
        self::assertSame('Confirmed Company A', $data['context']['company_name']);
        self::assertSame('Confirmed Company A', $data['tenant']['display_name']);
    }

    #[Test]
    public function projectsSingleDeduplicatedVerticalItemWithoutTopMenuOrCommands(): void
    {
        $ext = new class implements ShellNavigationExtensionPort {
            public function navigationEntries(AccessProof $proof): array
            {
                return [
                    [
                        'id' => 'aifina_main_nav',
                        'type' => 'item',
                        'section_group' => 'secondary',
                        'title' => 'Бухгалтерия',
                        'icon' => 'landmark-ledger',
                        'route' => '/vertical/aifina',
                        'top_menu' => [['id' => 'dup', 'title' => 'Дубль', 'route' => '/vertical/aifina']],
                        'quick_create' => ['title' => 'Создать поступление', 'action' => 'new_receipt'],
                        'compatibility' => [
                            'manifest_schema_version' => '2.0',
                            'adapter_version' => 'v1',
                            'ui_schema_version' => 'aifina.ui/v2',
                            'transport_version' => 'v1',
                        ],
                    ],
                    // Duplicate id must be ignored
                    [
                        'id' => 'aifina_main_nav',
                        'title' => 'Дубль',
                        'route' => '/vertical/aifina/other',
                    ],
                    // Duplicate route must be ignored
                    [
                        'id' => 'aifina_main_nav_dup',
                        'title' => 'Дубль маршрута',
                        'route' => '/vertical/aifina',
                    ],
                    // Unsafe route must be ignored
                    [
                        'id' => 'aifina_bad_route',
                        'title' => 'Внешний',
                        'route' => 'https://evil.example/app?ticket=1',
                    ],
                    // Incompatible adapter version must be ignored
                    [
                        'id' => 'aifina_old',
                        'title' => 'Старый',
                        'route' => '/vertical/aifina-old',
                        'compatibility' => [
                            'manifest_schema_version' => '1.0',
                            'adapter_version' => 'v1',
                            'ui_schema_version' => 'aifina.ui/v2',
                            'transport_version' => 'v1',
                        ],
                    ],
                ];
            }
        };

        $controller = new ShellBootstrapController(
            $this->passthroughTransaction(),
            new PgConnectionResolver($this->stubConnection()),
            $ext,
        );

        $request = Request::create('/api/v1/ui/bootstrap', 'GET', server: ['HTTP_HOST' => 'app.example']);
        $request->attributes->set(AccessProof::REQUEST_ATTRIBUTE, $this->makeProof(self::COMPANY_A));
        $request->attributes->set('flexcrm.tenant_route_meta', [
            'companies' => [(object) ['company_id' => self::COMPANY_A, 'name' => 'Co A', 'is_primary' => true]],
            'account_slug' => 'tenant-u',
        ]);

        $response = $controller($request);
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        /** @var array<string, mixed> $data */
        $data = $response->getData(true);
        $sidebar = $data['navigation']['sidebar'];
        $matches = array_values(array_filter(
            $sidebar,
            static fn (array $item): bool => str_starts_with((string) ($item['route'] ?? ''), '/vertical/'),
        ));

        self::assertCount(1, $matches);
        self::assertSame('aifina_main_nav', $matches[0]['id']);
        self::assertSame('/vertical/aifina', $matches[0]['route']);
        self::assertArrayNotHasKey('top_menu', $matches[0]);
        self::assertArrayNotHasKey('quick_create', $matches[0]);
        self::assertArrayNotHasKey('compatibility', $matches[0]);

        foreach ($sidebar as $item) {
            foreach (($item['top_menu'] ?? []) as $topItem) {
                self::assertStringNotContainsString('/vertical/aifina', (string) ($topItem['route'] ?? ''));
            }
        }
    }

    #[Test]
    public function revocationBetweenTwoBootstrapReadsRemovesItemAndChangesCapabilitiesHash(): void
    {
        $granted = true;
        $ext = new class($granted) implements ShellNavigationExtensionPort {
            public function __construct(private bool &$granted) {}

            public function navigationEntries(AccessProof $proof): array
            {
                if (!$this->granted) {
                    return [];
                }

                return [
                    [
                        'id' => 'aifina_main_nav',
                        'title' => 'Бухгалтерия',
                        'route' => '/vertical/aifina',
                    ],
                ];
            }
        };

        $controller = new ShellBootstrapController(
            $this->passthroughTransaction(),
            new PgConnectionResolver($this->stubConnection()),
            $ext,
        );

        $makeReq = function (): Request {
            $req = Request::create('/api/v1/ui/bootstrap', 'GET', server: ['HTTP_HOST' => 'app.example']);
            $req->attributes->set(AccessProof::REQUEST_ATTRIBUTE, $this->makeProof(self::COMPANY_A));
            $req->attributes->set('flexcrm.tenant_route_meta', [
                'companies' => [(object) ['company_id' => self::COMPANY_A, 'name' => 'Co A', 'is_primary' => true]],
                'account_slug' => 'tenant-u',
            ]);

            return $req;
        };

        /** @var array<string, mixed> $first */
        $first = $controller($makeReq())->getData(true);
        $granted = false;
        /** @var array<string, mixed> $second */
        $second = $controller($makeReq())->getData(true);

        $firstIds = array_column($first['navigation']['sidebar'], 'id');
        $secondIds = array_column($second['navigation']['sidebar'], 'id');

        self::assertCount(1, array_filter($firstIds, static fn (string $id): bool => $id === 'aifina_main_nav'));
        self::assertCount(0, array_filter($secondIds, static fn (string $id): bool => $id === 'aifina_main_nav'));
        self::assertNotSame(
            $first['context']['ui_capabilities_hash'],
            $second['context']['ui_capabilities_hash'],
        );
    }

    #[Test]
    public function failingNavigationExtensionPortFailsClosedWithoutBreakingCrmBootstrap(): void
    {
        $ext = new class implements ShellNavigationExtensionPort {
            public function navigationEntries(AccessProof $proof): array
            {
                throw new \RuntimeException('vertical host unavailable');
            }
        };

        $controller = new ShellBootstrapController(
            $this->passthroughTransaction(),
            new PgConnectionResolver($this->stubConnection()),
            $ext,
        );

        $request = Request::create('/api/v1/ui/bootstrap', 'GET', server: ['HTTP_HOST' => 'app.example']);
        $request->attributes->set(AccessProof::REQUEST_ATTRIBUTE, $this->makeProof(self::COMPANY_A));
        $request->attributes->set('flexcrm.tenant_route_meta', [
            'companies' => [(object) ['company_id' => self::COMPANY_A, 'name' => 'Co A', 'is_primary' => true]],
            'account_slug' => 'tenant-u',
        ]);

        $response = $controller($request);
        self::assertSame(200, $response->getStatusCode());

        /** @var array<string, mixed> $data */
        $data = $response->getData(true);
        $ids = array_column($data['navigation']['sidebar'], 'id');
        self::assertContains('sales', $ids);
        self::assertNotContains('aifina_main_nav', $ids);
    }

    private function passthroughTransaction(): OrgTransaction
    {
        return new class implements OrgTransaction {
            public function run(callable $fn): mixed
            {
                return $fn();
            }

            public function isActive(): bool
            {
                return true;
            }

            public function afterCommit(callable $fn): void {}

            public function scope(): ScopeContext
            {
                throw new \LogicException('Not used in unit test.');
            }

            public function acquireAdvisoryXactLock(string $lockKey): bool
            {
                return true;
            }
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
            static function (string $table) use ($usersQuery, $rolesQuery): Builder {
                return str_contains($table, 'org_users') ? $usersQuery : $rolesQuery;
            },
        );

        return $conn;
    }

    private function makeProof(string $companyId): AccessProof
    {
        return new readonly class(self::ACCOUNT_ID, $companyId, self::ACTOR_ID, self::ROLE_ID) implements AccessProof {
            public function __construct(
                private string $accountId,
                private string $companyId,
                private string $actorId,
                private string $roleId,
            ) {}

            public function allows(string $capability): bool { return false; }
            public function accountId(): string { return $this->accountId; }
            public function companyId(): string { return $this->companyId; }
            public function actorId(): string { return $this->actorId; }
            public function roleId(): string { return $this->roleId; }
            public function principalType(): string { return 'user'; }
            public function principalId(): string { return $this->actorId; }
            public function accessEpoch(): int { return 1; }
            public function policyEpoch(): int { return 1; }
            public function orgEpoch(): int { return 1; }
            public function effectivePermissions(): array { return []; }
            public function tokenAbilities(): array { return []; }
            public function sessionEpoch(): int { return 1; }
            public function roleRevision(): int { return 1; }
            public function sessionKey(): ?string { return null; }
            public function assignableRoleIds(): array { return []; }
        };
    }
}
