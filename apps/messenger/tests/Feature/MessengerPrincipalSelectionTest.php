<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Messenger;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Runtime\Tenancy\CellTenantBinding;
use FlexCrm\Messenger\MessengerHttpTenantResolver;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use Tenant\Enums\IsolationMode;

final class MessengerPrincipalSelectionTest extends TestCase
{
    public function testPrincipalSelectionRefusesProofThatOmitsRecoveryGeneration(): void
    {
        $accountId = UuidV7::generate();
        $incarnation = UuidV7::generate();
        $deployed = new CellTenantBinding($accountId, $incarnation, 'account:'.$accountId, '9');
        $request = Request::create('/api/v1/comms/channels', 'GET');
        $request->attributes->set(MessengerAccess::class, $this->access($accountId, $incarnation, 'account:'.$accountId, null));

        self::assertNull(MessengerHttpTenantResolver::principalSelection(
            $this->createStub(Application::class),
            $request,
            $deployed,
        ));
    }

    public function testPrincipalSelectionKeepsTheProofRecoveryGeneration(): void
    {
        $accountId = UuidV7::generate();
        $incarnation = UuidV7::generate();
        $deployed = new CellTenantBinding($accountId, $incarnation, 'account:'.$accountId, '9');
        $request = Request::create('/api/v1/comms/channels', 'GET');
        $request->attributes->set(MessengerAccess::class, $this->access($accountId, $incarnation, 'account:'.$accountId, '4'));

        $selection = MessengerHttpTenantResolver::principalSelection(
            $this->createStub(Application::class),
            $request,
            $deployed,
        );

        self::assertNotNull($selection);
        self::assertSame(IsolationMode::Tenant, $selection->mode);
        self::assertNotNull($selection->expectedBinding);
        self::assertSame('account:'.$accountId, $selection->expectedBinding->resourceRef);
        self::assertSame($incarnation, $selection->expectedBinding->incarnation);
        self::assertSame('4', $selection->expectedBinding->routeRevision);
    }

    private function access(string $accountId, string $incarnation, string $resourceRef, ?string $recoveryGeneration): MessengerAccess
    {
        $companyId = UuidV7::generate();

        return new MessengerAccess(
            new ScopeContext(
                'flexcrm',
                $accountId,
                $incarnation,
                $companyId,
                ScopeMode::Scoped,
                [$companyId],
                UuidV7::generate(),
                UuidV7::generate(),
                SchemaSearchPath::from(['comms', 'social', 'audit', 'integration', 'ext', 'pg_temp']),
                scopeGucNoun: 'company',
                binding: new TenantBindingExpectation($resourceRef, $incarnation, $recoveryGeneration),
            ),
            false,
            ['comms.messenger.enabled'],
        );
    }
}
