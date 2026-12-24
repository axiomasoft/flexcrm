<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Tests\Unit;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransaction;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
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
