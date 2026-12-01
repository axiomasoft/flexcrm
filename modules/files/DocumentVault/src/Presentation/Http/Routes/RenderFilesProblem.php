<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Http\Routes;

use Closure;
use FlexCrm\Modules\DocumentVault\Domain\Upload\UploadRefusal;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Controllers\FilesProblem;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;
use Vaulter\Drive\Exceptions\Nodes\NodeDeletionBlockedException;
use Vaulter\Exceptions\Contracts\ProblemException;

final class RenderFilesProblem
{
    public function handle(Request $request, Closure $next): Response
    {
        try {
            return $next($request);
        } catch (ValidationException) {
            return FilesProblem::response($request, 'validation_failed', 422);
        } catch (AuthenticationException) {
            return FilesProblem::response($request, 'authentication_required', 401);
        } catch (AuthorizationException) {
            return FilesProblem::response($request, 'forbidden', 403);
        } catch (UploadRefusal $failure) {
            return FilesProblem::response($request, $failure->problem, $failure->status, $failure->retryable);
        } catch (NodeDeletionBlockedException $failure) {
            $code = match (true) {
                str_contains($failure->getMessage(), ' Reason: legal_hold_active.') => 'legal_hold_active',
                str_contains($failure->getMessage(), ' Reason: legal_hold_custody_unavailable.') => 'legal_hold_custody_unavailable',
                default => 'node_deletion_blocked',
            };

            return FilesProblem::response($request, $code, 423);
        } catch (Throwable $failure) {
            if ($failure instanceof ProblemException) {
                $code = $failure->problemCode();

                return FilesProblem::response($request, self::safeCode($code), $failure->httpStatus());
            }
            if ($failure instanceof HttpExceptionInterface) {
                $status = $failure->getStatusCode();
                $code = match ($status) {
                    403 => 'forbidden',
                    404 => 'resource_unavailable',
                    422 => 'validation_failed',
                    503 => 'service_unavailable',
                    default => 'request_failed',
                };

                return FilesProblem::response($request, $code, $status, $status === 503, $failure->getHeaders());
            }

            throw $failure;
        }
    }

    private static function safeCode(string $code): string
    {
        $code = str_replace(['.', '-'], '_', strtolower($code));

        return preg_match('/\A[a-z][a-z0-9_]{1,95}\z/D', $code) === 1 ? $code : 'request_failed';
    }
}
