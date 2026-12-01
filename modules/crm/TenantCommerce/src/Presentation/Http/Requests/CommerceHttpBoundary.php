<?php

declare(strict_types=1);

namespace FlexCrm\Modules\TenantCommerce\Presentation\Http\Requests;

use Brick\Math\Exception\MathException;
use Closure;
use FlexCrm\Modules\Crm\Contracts\CrmProblem;
use FlexCrm\Modules\OrgStructure\Contracts\HttpProblemException;
use FlexCrm\Modules\TenantCommerce\Domain\TenantCommerceException;
use FlexCrm\Modules\TenantCommerce\Infrastructure\CommercePersistenceProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class CommerceHttpBoundary
{
    public function handle(Request $request, Closure $next): Response
    {
        try {
            return $next($request);
        } catch (TenantCommerceException|CrmProblem|HttpProblemException $error) {
            return $this->problem($error->errorCode, $error->status);
        } catch (ValidationException|MathException) {
            return $this->problem('validation_failed', 422);
        } catch (Throwable $error) {
            $problem = CommercePersistenceProblem::map($error);
            if ($problem === null) {
                throw $error;
            }

            return $this->problem($problem->errorCode, $problem->status);
        }
    }

    private function problem(string $code, int $status): JsonResponse
    {
        return new JsonResponse([
            'type' => 'urn:flexcrm:error:'.$code, 'error_code' => $code, 'status' => $status,
            'title' => Response::$statusTexts[$status],
        ], $status, ['Content-Type' => 'application/problem+json', 'Cache-Control' => 'no-store']);
    }
}
