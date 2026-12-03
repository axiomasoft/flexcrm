<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Presentation\Http\Routes;

use Closure;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Calendar\Domain\CalendarProblem;
use FlexCrm\Modules\Sales\Contracts\CrmProblem;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class CalendarHttpBoundary
{
    public function handle(Request $request, Closure $next): Response
    {
        try {
            $response = $next($request);
            $response->headers->set('Cache-Control', 'no-store');
            $response->headers->set('Referrer-Policy', 'no-referrer');

            return $response;
        } catch (WireError|CalendarProblem|CrmProblem $error) {
            return $this->problem($error->status, $error->errorCode, $error->getMessage());
        } catch (QueryException $query) {
            [$status, $code, $detail] = match ($query->errorInfo[0] ?? null) {
                '23503', '23505', '23P01' => [409, 'cal.record_conflict', 'A calendar record conflicts with this operation.'],
                '23514', '22001', '22007', '22P02' => [422, 'validation_failed', 'Invalid calendar input.'],
                '42501' => [403, 'authorization_denied', 'The calendar operation is unavailable.'],
                '55P03', '40001', '40P01' => [409, 'command_in_progress', 'Retry the calendar operation.'],
                default => [503, 'cal.unavailable', 'Calendar storage is temporarily unavailable.'],
            };

            return $this->problem($status, $code, $detail);
        }
    }

    private function problem(int $status, string $code, string $detail): JsonResponse
    {
        return new JsonResponse([
            'type' => 'urn:flexcrm:error:'.$code, 'title' => Response::$statusTexts[$status] ?? 'Calendar operation failed',
            'status' => $status, 'detail' => $detail, 'error_code' => $code, 'trace_id' => bin2hex(random_bytes(16)),
        ], $status, ['Content-Type' => 'application/problem+json', 'Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']
            + ($status === 429 ? ['Retry-After' => '60'] : []));
    }
}
