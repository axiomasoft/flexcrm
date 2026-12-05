<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Tenancy;

use App\Tenancy\CalendarCredentialAdmission;
use App\Tenancy\TenantRuntimeServiceProvider;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Selection;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Exceptions\Context\ScopeRequired;

require_once dirname(__DIR__, 3).'/app/Tenancy/TenantRuntimeServiceProvider.php';

final class TenantHttpAdmissionSelectionTest extends TestCase
{
    public function testResolveSelectionRejectsUnverifiedSelectionAttribute(): void
    {
        $request = Request::create('/api/v1/org/companies', 'GET');
        $request->attributes->set(Selection::class, $this->tenantSelection());

        $this->expectException(ScopeRequired::class);
        TenantRuntimeServiceProvider::resolveSelection($request, new Container());
    }

    public function testResolveSelectionDoesNotFallBackToSelectionWhenAdmissionReturnsNull(): void
    {
        $request = Request::create('/api/v1/org/companies', 'GET');
        $request->attributes->set(Selection::class, $this->tenantSelection());
        $app = new Container();
        $app->instance('crm.tenancy.http_admission', static fn (Request $request): mixed => null);

        $this->expectException(ScopeRequired::class);
        TenantRuntimeServiceProvider::resolveSelection($request, $app);
    }

    public function testResolveSelectionAcceptsHostClosureAndVerifiedAdmissionAttributesOnly(): void
    {
        $selection = $this->tenantSelection();
        $app = new Container();
        $app->instance('crm.tenancy.http_admission', static fn (Request $request): Selection => $selection);
        $fromHost = TenantRuntimeServiceProvider::resolveSelection(Request::create('/api/v1/org/companies', 'GET'), $app);
        self::assertSame($selection, $fromHost);

        $request = Request::create('/caldav/', 'GET');
        $request->attributes->set(CalendarCredentialAdmission::class, $selection);
        $request->attributes->set(Selection::class, Selection::central(new ProfileRef('central', 1)));
        self::assertSame($selection, TenantRuntimeServiceProvider::resolveSelection($request, new Container()));
    }

    public function testResolveSelectionRejectsNonTenantOrUnboundAdmissionSelection(): void
    {
        $app = new Container();
        $app->instance('crm.tenancy.http_admission', static fn (Request $request): Selection => Selection::tenant(
            new IsolationIdentity('account', '0194f3a0-0001-7000-8000-000000000001'),
            new ProfileRef('laravel-pg-database', 1),
        ));

        $this->expectException(ScopeRequired::class);
        TenantRuntimeServiceProvider::resolveSelection(Request::create('/api/v1/org/companies', 'GET'), $app);
    }

    private function tenantSelection(): Selection
    {
        return Selection::tenant(
            new IsolationIdentity('account', '0194f3a0-0001-7000-8000-000000000001'),
            new ProfileRef('laravel-pg-database', 1),
            [],
            new BindingExpectation('pg:acc-1', '0194f3a0-0001-7000-8000-000000000001', '7'),
        );
    }
}
