<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Presentation\Http\Requests;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Runtime\Http\ProblemProjector;
use FlexChassis\Runtime\Http\ProblemProjectorConfig;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

final class OrgHttpBoundary
{
    public function handle(Request $request, Closure $next): Response
    {
        try {
            return $next($request);
        } catch (DomainProblem $error) {
            return self::project($request, $error);
        } catch (WireError $error) {
            return self::project($request, OrganizationProblems::fromCode(str_replace('.', '_', $error->errorCode), $error->status, $error->retryable));
        } catch (QueryException $error) {
            $detail = $error->errorInfo[2] ?? '';
            $state = $error->errorInfo[0] ?? '';
            [$code, $status] = match (true) {
                $state === 'P0001' && str_contains($detail, 'stale_authz_fence') => ['authorization_changed', 409],
                $state === 'P0001' && str_contains($detail, 'quota_exceeded') => ['quota_exceeded', 402],
                $state === 'P0001' && str_contains($detail, 'lockout_prevented.last_company_owner') => ['lockout_prevented_last_company_owner', 403],
                $state === '55P03' => ['command_in_progress', 409],
                $state === '23505' => ['org_resource_conflict', 409],
                $state === '23503' => ['resource_not_found', 404],
                default => ['tenant_authority_unavailable', 503],
            };

            return self::project($request, OrganizationProblems::fromCode(
                $code,
                $status,
                in_array($code, ['command_in_progress', 'tenant_authority_unavailable', 'authorization_changed'], true),
            ));
        } catch (TooManyRequestsHttpException) {
            return self::project($request, OrganizationProblems::fromCode('rate_limit_exceeded', 429, true));
        }
    }

    private static function project(Request $request, DomainProblem $problem): Response
    {
        $trace = $request->headers->get('traceparent');
        $traceId = is_string($trace) && preg_match('/\A00-([a-f0-9]{32})-[a-f0-9]{16}-[a-f0-9]{2}\z/', $trace, $m) === 1
            ? $m[1]
            : bin2hex(random_bytes(16));

        return (new ProblemProjector(new ProblemProjectorConfig(errorUrnPrefix: 'urn:flexcrm:error:')))
            ->toRestResponse($problem, $traceId, $request->getPathInfo());
    }
}
