<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Access;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Runtime\Http\ProblemProjector;
use FlexChassis\Runtime\Http\ProblemProjectorConfig;
use FlexChassis\Wire\WireError;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

final class CrmHttpBoundary
{
    public function handle(Request $request, Closure $next): Response
    {
        $traceId = self::traceId($request);
        try {
            return $next($request);
        } catch (DomainProblem $error) {
            return (new ProblemProjector(new ProblemProjectorConfig(errorUrnPrefix: 'urn:flexcrm:error:')))
                ->toRestResponse($error, $traceId, $request->getPathInfo());
        } catch (WireError $error) {
            return self::problem($error->status, $error->errorCode, $error->getMessage(), $error->retryable, $traceId);
        } catch (TooManyRequestsHttpException) {
            return self::problem(429, 'rate_limit_exceeded', 'Rate limit exceeded.', true, $traceId);
        } catch (QueryException $error) {
            [$status, $code, $detail, $retryable] = self::mapSqlError($error);

            return self::problem($status, $code, $detail, $retryable, $traceId);
        }
    }

    /** @return array{0: int, 1: string, 2: string, 3: bool} */
    private static function mapSqlError(QueryException $error): array
    {
        $state = (string) ($error->errorInfo[0] ?? '');

        return match ($state) {
            '23503' => [404, 'resource_not_found', 'Referenced CRM record was not found.', false],
            '23505' => [409, 'crm_record_conflict', 'CRM record conflicts with an existing record.', false],
            '23514', '22001', '22P02' => [422, 'validation_failed', 'CRM record failed validation.', false],
            '42501' => [403, 'authorization_denied', 'The requested operation is unavailable.', false],
            '55P03', '40001', '40P01' => [409, 'command_in_progress', 'Operation in progress; retry.', true],
            '57014' => [504, 'deadline_exceeded', 'CRM operation timed out.', true],
            'P0001' => self::mapPlpgsqlError($error->getMessage()),
            default => [503, 'crm_unavailable', 'CRM service is temporarily unavailable.', true],
        };
    }

    /** @return array{0: int, 1: string, 2: string, 3: bool} */
    private static function mapPlpgsqlError(string $message): array
    {
        if (str_contains($message, 'quota_exceeded')) {
            return [402, 'quota_exceeded', 'CRM quota limit reached.', false];
        }
        if (str_contains($message, 'stale_authz_fence')) {
            return [409, 'stale_authz_fence', 'Authorization state changed; retry.', true];
        }

        return [422, 'validation_failed', 'CRM operation was rejected.', false];
    }

    private static function problem(int $status, string $code, string $detail, bool $retryable, string $traceId): JsonResponse
    {
        $safeCode = preg_match('/\A[a-z][a-z0-9_.]{1,95}\z/', $code) === 1 ? $code : 'crm_error';
        $safeDetail = mb_substr(trim($detail) !== '' ? trim($detail) : 'CRM request failed.', 0, 1000);
        $payload = [
            'type' => 'urn:flexcrm:error:'.$safeCode,
            'title' => Response::$statusTexts[$status] ?? 'CRM error',
            'status' => $status,
            'detail' => $safeDetail,
            'error_code' => $safeCode,
            'retryable' => $retryable,
            'trace_id' => $traceId,
        ];
        $headers = ['Content-Type' => 'application/problem+json', 'Cache-Control' => 'no-store'];
        if ($retryable) {
            $payload['retry_after'] = 1;
            $headers['Retry-After'] = '1';
        }

        return new JsonResponse($payload, $status, $headers);
    }

    private static function traceId(Request $request): string
    {
        $header = $request->header('traceparent');
        if (is_string($header) && preg_match('/\A[0-9a-f]{2}-([0-9a-f]{32})-[0-9a-f]{16}-[0-9a-f]{2}\z/', $header, $matches) === 1) {
            return $matches[1];
        }

        return bin2hex(random_bytes(16));
    }
}
