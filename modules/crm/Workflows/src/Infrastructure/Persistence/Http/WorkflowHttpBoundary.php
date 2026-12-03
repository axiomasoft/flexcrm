<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Infrastructure\Persistence\Http;

use Closure;
use FlexChassis\Wire\WireError;
use FlexChassis\Kernel\Problem\DomainProblem;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class WorkflowHttpBoundary
{
    public function handle(Request $request, Closure $next): Response
    {
        try {
            return $next($request);
        } catch (DomainProblem|WireError $error) {
            $status = ($error instanceof DomainProblem ? $error->httpStatus() : $error->status);
            $code = $error instanceof DomainProblem && str_starts_with($error->errorCode, 'protocol.')
                ? 'validation_failed'
                : $error->errorCode;
            if ($error instanceof DomainProblem && str_starts_with($error->errorCode, 'protocol.')) {
                $status = 422;
            }
        } catch (QueryException $query) {
            [$status, $code] = match ($query->errorInfo[0] ?? null) {
                '55P03', '40001', '40P01' => [409, 'command_in_progress'],
                '23503', '23505' => [409, 'wfl_record_conflict'],
                '23514', '22P02', '22001' => [422, 'validation_failed'],
                '42501' => [403, 'authorization_denied'],
                '57014' => [504, 'deadline_exceeded'],
                default => [503, 'wfl_storage_unavailable'],
            };
            if ($status === 503) {
                report($query);
            }
        }

        return new JsonResponse([
            'type' => 'urn:flexcrm:error:'.$code, 'title' => Response::$statusTexts[$status] ?? 'Workflow error',
            'status' => $status, 'error_code' => $code,
        ], $status, ['Content-Type' => 'application/problem+json', 'Cache-Control' => 'no-store']);
    }
}
