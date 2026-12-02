<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Presentation\Http;

use Closure;
use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Audit\Domain\{ActiveAuditRole, AuditAccess};
use Illuminate\Http\Request;

final readonly class AuditPrincipal
{
    /** @param (Closure(Request): ?AuditAccess)|null $host */
    public function __construct(private ?Closure $host = null) {}

    public function resolve(Request $request): AuditAccess
    {
        $access = $request->attributes->get(AuditAccess::class);
        if (!$access instanceof AuditAccess) {
            $role = $request->attributes->get(ActiveAuditRole::class);
            if ($role instanceof ActiveAuditRole) {
                $access = new AuditAccess($role->scope, $role->permissions());
            } elseif ($this->host !== null) {
                $access = ($this->host)($request);
            }
        }
        if (!$access instanceof AuditAccess) {
            throw new DomainProblem(ProblemCategory::Authorization, 'audit.access_denied', 'Audit access denied.');
        }

        $request->attributes->set(AuditAccess::class, $access);

        return $access;
    }
}
