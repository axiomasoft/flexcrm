<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Infrastructure\AzGuard;

use App\Tenancy\OrgScopeExtensionDecoder;
use App\Tenancy\OrgScopeFacility;
use AzGuard\Contracts\Scopes\AssignmentScopeResolver;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;

final readonly class CompanyScopeResolver implements AssignmentScopeResolver
{
    public function __construct(private Container $app) {}

    public function resolve(Request $request): ?AssignmentScopeRef
    {
        $frame = $this->app->bound(OrgScopeFacility::ACTIVE) ? $this->app->make(OrgScopeFacility::ACTIVE) : null;

        return $frame instanceof OrgScopeFacility
            ? AssignmentScopeRef::of('company', OrgScopeExtensionDecoder::requiredScope($frame->isolation)['companyId']) : null;
    }
}
