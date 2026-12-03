<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Presentation\Api\Requests;

use Closure;
use FlexChassis\Kernel\Database\DirectStateMutationException;
use FlexChassis\Wire\WireError;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Workflows\Contracts\StageWorkflowFailure;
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
        } catch (DomainProblem|WireError|StageWorkflowFailure $error) {
            [$status, $code] = [($error instanceof DomainProblem ? $error->httpStatus() : $error->status), $error->errorCode];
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
