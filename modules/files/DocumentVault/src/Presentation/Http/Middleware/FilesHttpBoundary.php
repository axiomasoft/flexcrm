<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Runtime\Http\ProblemProjector;
use FlexChassis\Runtime\Http\ProblemProjectorConfig;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Modules\DocumentVault\Domain\Upload\UploadRefusal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\NodeDeletionBlockedException;
use Vaulter\Exceptions\Contracts\ProblemException;

/**
 * Translates DocumentVault / Vaulter boundary exceptions into DomainProblem and delegates rendering to ProblemProjector.
 */
final class FilesHttpBoundary
{
    public function handle(Request $request, Closure $next): Response
    {
        try {
            return $next($request);
        } catch (DomainProblem $problem) {
            return self::project($request, $problem);
        } catch (ValidationException) {
            return self::project($request, DocumentVaultProblems::fromCode('validation_failed', 422));
        } catch (AuthenticationException) {
            return self::project($request, DocumentVaultProblems::fromCode('authentication_required', 401));
        } catch (AuthorizationException) {
            return self::project($request, DocumentVaultProblems::fromCode('forbidden', 403));
        } catch (UploadRefusal $failure) {
            return self::project($request, DocumentVaultProblems::fromUploadRefusal($failure));
        } catch (NodeDeletionBlockedException $failure) {
            $code = match (true) {
                str_contains($failure->getMessage(), ' Reason: legal_hold_active.') => 'legal_hold_active',
                str_contains($failure->getMessage(), ' Reason: legal_hold_custody_unavailable.') => 'legal_hold_custody_unavailable',
                default => 'node_deletion_blocked',
            };

            return self::project($request, DocumentVaultProblems::fromCode($code, 423));
        } catch (QueryException $error) {
            if (($error->errorInfo[0] ?? null) === 'P0423') {
                return self::project($request, DocumentVaultProblems::legalHoldLocked());
            }

            throw $error;
        } catch (Throwable $failure) {
            if ($failure instanceof ProblemException) {
                return self::project($request, DocumentVaultProblems::fromCode($failure->problemCode(), $failure->httpStatus()));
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
                $response = self::project($request, DocumentVaultProblems::fromCode($code, $status, $status === 503));
                foreach ($failure->getHeaders() as $name => $value) {
                    if (is_string($name) && ! $response->headers->has($name)) {
                        $response->headers->set($name, $value);
                    }
                }

                return $response;
            }

            throw $failure;
        }
    }

    public static function project(Request $request, DomainProblem $problem): Response
    {
        $traceparent = $request->headers->all('traceparent');
        $traceId = count($traceparent) === 1
            && preg_match('/\A00-([0-9a-f]{32})-[0-9a-f]{16}-[0-9a-f]{2}\z/D', $traceparent[0], $parts) === 1
            && $parts[1] !== str_repeat('0', 32)
            ? $parts[1]
            : bin2hex(random_bytes(16));

        return (new ProblemProjector(new ProblemProjectorConfig(errorUrnPrefix: 'urn:flexcrm:error:')))
            ->toRestResponse($problem, $traceId, $request->getPathInfo());
    }
}
