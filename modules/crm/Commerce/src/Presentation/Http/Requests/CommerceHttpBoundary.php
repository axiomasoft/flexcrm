<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Presentation\Http\Requests;

use Brick\Math\Exception\MathException;
use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Commerce\Infrastructure\CommercePersistenceErrorMapper;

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
        } catch (DomainProblem $error) {
            return $this->problem($error->errorCode, $error->httpStatus());
        } catch (ValidationException|MathException) {
            return $this->problem('validation_failed', 422);
        } catch (Throwable $error) {
            $problem = CommercePersistenceErrorMapper::map($error);
            if ($problem === null) {
                throw $error;
            }

            return $this->problem($problem->errorCode, $problem->httpStatus());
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
