<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tests;

use FlexChassis\Runtime\Tenancy\CellHttpTenantAdmission;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Selection;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Exceptions\Context\ScopeRequired;

final class CellHttpTenantAdmissionTest extends TestCase
{
    public function testResolveSelectionRejectsUnverifiedSelectionAttribute(): void
    {
        $request = Request::create('/api/v1/items', 'GET');
        $request->attributes->set(Selection::class, $this->tenantSelection());

        $this->expectException(ScopeRequired::class);
        CellHttpTenantAdmission::resolveSelection($request, new Container(), 'host.tenancy.http_admission');
    }

    public function testResolveSelectionAcceptsAdmissionAttributeAndHostClosureOnly(): void
    {
        $selection = $this->tenantSelection();
        $request = Request::create('/api/v1/items', 'GET');
        $request->attributes->set(CellHttpTenantAdmission::SELECTION_ATTRIBUTE, $selection);
        $request->attributes->set(Selection::class, Selection::central(new ProfileRef('central', 1)));

        $resolved = CellHttpTenantAdmission::resolveSelection($request, new Container(), 'host.tenancy.http_admission');
        self::assertSame($selection, $resolved);

        $app = new Container();
        $app->instance('host.tenancy.http_admission', static fn (Request $request): Selection => $selection);
        $fromHost = CellHttpTenantAdmission::resolveSelection(Request::create('/api/v1/items', 'GET'), $app, 'host.tenancy.http_admission');
        self::assertSame($selection, $fromHost);
    }

    public function testResolveSelectionRejectsNonTenantOrUnboundAdmissionSelection(): void
    {
        $request = Request::create('/api/v1/items', 'GET');
        $request->attributes->set(
            CellHttpTenantAdmission::SELECTION_ATTRIBUTE,
            Selection::tenant(
                new IsolationIdentity('account', '0194f3a0-0001-7000-8000-000000000001'),
                new ProfileRef('laravel-scoped', 1),
            ),
        );

        $this->expectException(ScopeRequired::class);
        CellHttpTenantAdmission::resolveSelection($request, new Container(), 'host.tenancy.http_admission');
    }

    private function tenantSelection(): Selection
    {
        return Selection::tenant(
            new IsolationIdentity('account', '0194f3a0-0001-7000-8000-000000000001'),
            new ProfileRef('laravel-scoped', 1),
            [],
            new BindingExpectation('pg:acc-1', '0194f3a0-0001-7000-8000-000000000001', '7'),
        );
    }
}
