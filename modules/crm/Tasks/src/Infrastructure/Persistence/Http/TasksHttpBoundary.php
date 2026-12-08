<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Persistence\Http;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Packman\Errors\Enums\ErrorCategory;
use Packman\Panels\Exceptions\SavedViews\SavedViewException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Throwable;

final class TasksHttpBoundary
{
    public function handle(Request $request, Closure $next): Response
    {
        try {
            return $next($request);
        } catch (Throwable $error) {
            return self::project($error) ?? throw $error;
        }
    }

    /** Project inside the route registrar, before Laravel renders controller exceptions. */
    public static function project(Throwable $error): ?JsonResponse
    {
        if ($error instanceof DomainProblem) {
            $code = str_starts_with($error->errorCode, 'protocol.') ? 'validation_failed' : $error->errorCode;
            $status = str_starts_with($error->errorCode, 'protocol.') ? 422 : $error->httpStatus();

            return self::problem(new WireError($code, $status, $error->getMessage(), $error->isRetryable()));
        }
        if ($error instanceof WireError || $error instanceof TaskRuleViolation) {
            return self::problem($error);
        }
        if ($error instanceof SavedViewException) {
            [$code, $status] = match ($error->errorDescriptor()->category) {
                ErrorCategory::Authorization => ['authorization_denied', 403],
                ErrorCategory::Conflict => ['saved_view_conflict', 409],
                ErrorCategory::NotFound => ['resource_not_found', 404],
                default => ['validation_failed', 422],
            };

            return self::problem(new WireError($code, $status, $error->getMessage()));
        }
        if ($error instanceof TooManyRequestsHttpException) {
            return self::problem(new WireError('rate_limit_exceeded', 429, 'Rate limit exceeded.', retryable: true));
        }
        if ($error instanceof QueryException) {
            return self::problem(match ($error->errorInfo[0] ?? null) {
                '23503' => new WireError('tsk_reference_conflict', 409, 'A referenced record is missing or still in use.'),
                '23505' => new WireError('tsk_record_conflict', 409, 'The record conflicts with an existing record.'),
                '23514', '22001', '22007', '22P02' => new WireError('validation_failed', 422, 'Invalid task input.'),
                '42501' => new WireError('authorization_denied', 403, 'The requested operation is unavailable.'),
                '55P03', '40001', '40P01' => new WireError('command_in_progress', 409, 'Retry the task operation.', retryable: true),
                '57014' => new WireError('deadline_exceeded', 504, 'The task operation timed out.', retryable: true),
                default => new WireError('tsk_unavailable', 503, 'Task storage is temporarily unavailable.', retryable: true),
            });
        }

        return null;
    }

    private static function problem(WireError|TaskRuleViolation $error): JsonResponse
    {
        $retryable = $error->retryable;
        $payload = [
            'type' => 'urn:flexcrm:error:'.$error->errorCode,
            'title' => Response::$statusTexts[$error->status] ?? 'Task operation failed',
            'status' => $error->status,
            'detail' => $error->getMessage(),
            'error_code' => $error->errorCode,
            'retryable' => $retryable,
            'trace_id' => bin2hex(random_bytes(16)),
        ];
        $headers = ['Content-Type' => 'application/problem+json', 'Cache-Control' => 'no-store'];
        if ($retryable) {
            $payload['retry_after'] = 1;
            $headers['Retry-After'] = '1';
        }

        return new JsonResponse($payload, $error->status, $headers);
    }
}
