<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Presentation\Http\Resources;

use Closure;
use FlexChassis\Wire\WireError;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class ConstructionProblem
{
    public function handle(Request $request, Closure $next): Response
    {
        try {
            $response = $next($request);
            $response->headers->set('Cache-Control', 'no-store');
            return $response;
        } catch (QueryException $error) {
            return self::problem(...self::databaseProblem($error->errorInfo[0] ?? '', $error->errorInfo[2] ?? ''));
        } catch (AuthorizationException) {
            return self::problem(403, 'construction_access_denied');
        } catch (WireError $error) {
            return self::problem($error->status, $error->errorCode);
        } catch (HttpExceptionInterface $error) {
            return self::problem($error->getStatusCode(), 'construction_request_failed');
        }
    }

    public static function databaseProblem(string $state, string $message): array
    {
        if ($state === '23514' && preg_match('/\bCNS_(?:OVERBILLING_LIMIT_EXCEEDED|CHANGE_ORDER_REQUIRED|CHANGE_ORDER_NOT_APPROVED)\b/', $message)) {
            return [409, 'cns_overbilling_limit_exceeded'];
        }
        if ($state === '55000' && str_contains($message, 'CNS_LEGAL_HOLD_402FZ')) {
            return [423, 'cns_legal_hold_402fz'];
        }
        return match ($state) {
            '42501' => [403, 'construction_access_denied'],
            '55000', '23505' => [409, 'construction_state_conflict'],
            '23502', '23503', '23514', '22003' => [422, 'construction_invalid_record'],
            default => [503, 'construction_unavailable'],
        };
    }

    private static function problem(int $status, string $code): JsonResponse
    {
        return response()->json(['type' => 'urn:flexcrm:problem:'.$code, 'title' => $code,
            'status' => $status, 'error_code' => $code], $status, [
            'Content-Type' => 'application/problem+json', 'Cache-Control' => 'no-store',
        ]);
    }
}
