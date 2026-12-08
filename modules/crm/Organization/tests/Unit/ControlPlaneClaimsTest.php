<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Tests\Unit;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransaction;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\ControlPlaneClaims;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgAccessProof;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

final class ControlPlaneClaimsTest extends TestCase
{
    public function test_claims_require_the_same_admitted_actor_company_account_and_role_as_the_bound_scope(): void
    {
        $binding = ['accountId' => UuidV7::generate(), 'companyId' => UuidV7::generate(), 'actorId' => UuidV7::generate(), 'roleId' => UuidV7::generate()];
        $tx = $this->createStub(OrgTransaction::class);
        $tx->method('run')->willReturnCallback(static fn (callable $work): mixed => $work());
        $tx->method('scope')->willReturn(new ScopeContext('flexcrm', $binding['accountId'], 'incarnation', $binding['companyId'],
            ScopeMode::Scoped, [], $binding['actorId'], $binding['roleId'], SchemaSearchPath::from(['org', 'pg_temp']), activeRoleSlug: 'employee'));
        $claims = new ControlPlaneClaims($tx);
        $request = Request::create('/');
        $proof = static fn (array $identities): OrgAccessProof => new OrgAccessProof(...($identities + [
            'principalType' => 'spa', 'principalId' => 'session', 'accessEpoch' => 2, 'policyEpoch' => 7, 'orgEpoch' => 3,
            'effectivePermissions' => [], 'roleRevision' => 4,
        ]));
        $request->attributes->set(AccessProof::REQUEST_ATTRIBUTE, $proof($binding));
        $captured = $claims->capture($request);
        self::assertSame($binding['companyId'], $captured['company_id']);
        self::assertSame('scoped', $captured['company_mode']);
        self::assertSame('employee', $captured['active_role_slug']);
        self::assertSame(7, $captured['policy_epoch']);
        foreach (array_keys($binding) as $identity) {
            $request->attributes->set(AccessProof::REQUEST_ATTRIBUTE, $proof(array_replace($binding, [$identity => UuidV7::generate()])));
            try {
                $claims->capture($request);
                self::fail('Mismatched '.$identity.' was accepted.');
            } catch (DomainProblem $error) {
                self::assertSame(403, $error->httpStatus());
            }
        }
    }
}
