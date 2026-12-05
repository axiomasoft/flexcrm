<?php

declare(strict_types=1);

namespace FlexCrm\Tests\AiGateway;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Runtime\Tenancy\CellTenantBinding;
use FlexCrm\Ai\Tenancy\AiHttpTenantResolver;
use FlexCrm\Modules\McpHub\Domain\Context\FlexMcpScopeContext;
use FlexCrm\Modules\McpHub\Infrastructure\FlexMcpScopeAuthenticator;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2).'/app/Tenancy/AiHttpTenantResolver.php';

final class AiPrincipalSelectionTest extends TestCase
{
    public function testPrincipalSelectionRefusesScopeThatOmitsRecoveryGeneration(): void
    {
        $accountId = UuidV7::generate();
        $incarnation = UuidV7::generate();
        $deployed = new CellTenantBinding($accountId, $incarnation, 'account:'.$accountId, '9');
        $request = Request::create('/mcp', 'POST');
        $app = $this->createStub(Application::class);
        $app->method('bound')->willReturnCallback(
            static fn (string $abstract): bool => $abstract === FlexMcpScopeAuthenticator::class,
        );
        $app->method('make')->willReturn(new class($accountId) {
            public function __construct(private string $accountId) {}

            public function authenticate(string $requestUri, array $headers): FlexMcpScopeContext
            {
                return new FlexMcpScopeContext(
                    accountId: $this->accountId,
                    tenantDbName: 'acc_test',
                    companyId: '01950000-0000-7000-8000-000000000002',
                    actorId: '01950000-0000-7000-8000-000000000003',
                    activeRoleId: '01950000-0000-7000-8000-000000000004',
                    accountTariffSlots: [],
                    accountTariffFeatures: [],
                    userAppSeats: [],
                    activeRoleCapabilities: [],
                    agentAllowlist: null,
                    revocationEpoch: 1,
                    policyEpoch: 1,
                    roleEpoch: 1,
                    appSeatEpoch: 1,
                    tariffSnapshotId: 'snap',
                    hostScopeHash: str_repeat('ab', 32),
                    authTransport: 'oauth21_bearer',
                );
            }
        });

        self::assertNull(AiHttpTenantResolver::principalSelection($app, $request, $deployed));
    }

    public function testPrincipalSelectionKeepsProofRecoveryGenerationWhenPresent(): void
    {
        $accountId = UuidV7::generate();
        $incarnation = UuidV7::generate();
        $deployed = new CellTenantBinding($accountId, $incarnation, 'account:'.$accountId, '9');
        $request = Request::create('/api/mcp', 'POST');
        $app = $this->createStub(Application::class);
        $app->method('bound')->willReturn(true);
        $app->method('make')->willReturn(new class($accountId, $incarnation) {
            public function __construct(private string $accountId, private string $incarnation) {}

            public function authenticate(string $requestUri, array $headers): FlexMcpScopeContext
            {
                return new FlexMcpScopeContext(
                    accountId: $this->accountId,
                    tenantDbName: 'acc_test',
                    companyId: '01950000-0000-7000-8000-000000000002',
                    actorId: '01950000-0000-7000-8000-000000000003',
                    activeRoleId: '01950000-0000-7000-8000-000000000004',
                    accountTariffSlots: [],
                    accountTariffFeatures: [],
                    userAppSeats: [],
                    activeRoleCapabilities: [],
                    agentAllowlist: null,
                    revocationEpoch: 1,
                    policyEpoch: 1,
                    roleEpoch: 1,
                    appSeatEpoch: 1,
                    tariffSnapshotId: 'snap',
                    hostScopeHash: str_repeat('ab', 32),
                    authTransport: 'oauth21_bearer',
                    resourceRef: 'account:'.$this->accountId,
                    incarnation: $this->incarnation,
                    recoveryGeneration: '4',
                );
            }
        });

        $selection = AiHttpTenantResolver::principalSelection($app, $request, $deployed);

        self::assertNotNull($selection);
        self::assertSame('tenant', $selection->mode);
        self::assertNotNull($selection->expectedBinding);
        self::assertSame('account:'.$accountId, $selection->expectedBinding->resourceRef);
        self::assertSame($incarnation, $selection->expectedBinding->incarnation);
        self::assertSame('4', $selection->expectedBinding->routeRevision);
    }
}
