<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Presentation\Api\Requests;

use Closure;
use FlexChassis\Kernel\Database\DirectStateMutationException;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowProblem;
use FlexCrm\Modules\DynamicProcesses\Domain\SmartProcess\SmartProcessProblem;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class SmartProcessHttpBoundary
{
    public function handle(Request $request, Closure $next): Response
    {
        try {
            return $next($request);
        } catch (SmartProcessProblem|WireError|WorkflowProblem $error) {
            [$status, $code] = [$error->status, $error->errorCode];
        } catch (DirectStateMutationException) {
            [$status, $code] = [422, 'sp_direct_stage_mutation'];
        } catch (QueryException $error) {
            [$status, $code] = match ($error->errorInfo[0] ?? null) {
                '55P03', '40001', '40P01' => [409, 'command_in_progress'],
                '23505' => [409, 'sp_unique_conflict'],
                '23503' => [409, 'sp_reference_conflict'],
                '22003', '22007', '22008', '23514', '22P02', '22001' => [422, 'validation_failed'],
                '42501' => [403, 'authorization_denied'],
                '57014' => [504, 'deadline_exceeded'],
                default => [503, 'sp_storage_unavailable'],
            };
            if ($status === 503) {
                report($error);
            }
        }

        return new JsonResponse([
            'type' => 'urn:flexcrm:error:'.$code, 'title' => Response::$statusTexts[$status] ?? 'Smart Process error',
            'status' => $status, 'error_code' => $code,
        ], $status, ['Content-Type' => 'application/problem+json', 'Cache-Control' => 'no-store']);
    }
}
