<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\AzGuard;

use App\Tenancy\OrgScopeFacility;
use FlexChassis\Runtime\Tenancy\ActiveScopeFrame;
use AzGuard\Contracts\Tenancy\TenantMembership;
use AzGuard\Contracts\Tenancy\TenantResolver;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;

final readonly class FlexCrmTenantResolver implements TenantResolver, TenantMembership
{
    public function __construct(private Container $app) {}

    public function resolve(Request $request): ?TenantRef
    {
        $frame = $this->app->bound(OrgScopeFacility::ACTIVE) ? $this->app->make(OrgScopeFacility::ACTIVE) : null;

        return $frame instanceof ActiveScopeFrame ? TenantRef::of('account', $frame->isolation->identity->id) : null;
    }

    public function isMember(SubjectRef $subject, TenantRef $tenant): bool
    {
        $context = $this->app->make(FlexCrmAccessContext::class);
        $claims = $context->claims();
        $context->snapshot();

        return $tenant->type() === 'account' && $tenant->id() === $claims['account_id']
            && $subject->type() === $claims['principal_type'] && $subject->id() === $claims['principal_id'];
    }
}
