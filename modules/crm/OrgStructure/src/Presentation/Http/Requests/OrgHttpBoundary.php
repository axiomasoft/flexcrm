<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Presentation\Http\Requests;

use Closure;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\OrgStructure\Contracts\HttpProblemException;
use FlexCrm\Modules\OrgStructure\Contracts\Exceptions\OrgConcurrencyException;
use FlexCrm\Modules\OrgStructure\Contracts\Exceptions\OrgNotFoundException;
use FlexCrm\Modules\OrgStructure\Contracts\Exceptions\OrgValidationException;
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
        } catch (OrgProblem $error) {
            return $error->render($request);
        } catch (WireError|HttpProblemException $error) {
            return (new OrgProblem(str_replace('.', '_', $error->errorCode), $error->status, $error->retryable))->render($request);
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
            return (new OrgProblem($code, $status, in_array($code, ['command_in_progress', 'tenant_authority_unavailable', 'authorization_changed'], true)))->render($request);
        } catch (OrgConcurrencyException) {
            return (new OrgProblem('command_in_progress', 409, true))->render($request);
        } catch (OrgNotFoundException) {
            return (new OrgProblem('resource_not_found', 404))->render($request);
        } catch (OrgValidationException) {
            return (new OrgProblem('validation_failed', 422))->render($request);
        } catch (TooManyRequestsHttpException) {
            return (new OrgProblem('rate_limit_exceeded', 429, true))->render($request);
        }
    }
}
