<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Runtime\Http\ProblemProjector;
use FlexChassis\Runtime\Http\ProblemProjectorConfig;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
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
 * Maps DocumentVault exceptions to canonical Ring 0 {@see DomainProblem} (`urn:flexcrm:error:files:<reason>`)
 * and delegates HTTP/Wire/MCP rendering to {@see ProblemProjector} (`ADR-N04`).
 */
final readonly class FilesDomainProblemMapper
{
    public const string ERROR_URN_PREFIX = 'urn:flexcrm:error:';

    private ProblemProjector $projector;

    public function __construct(?ProblemProjector $projector = null)
    {
        $this->projector = $projector ?? new ProblemProjector(new ProblemProjectorConfig(
            errorUrnPrefix: self::ERROR_URN_PREFIX,
        ));
    }

    public function handle(Request $request, Closure $next): Response
    {
        try {
            return $next($request);
        } catch (Throwable $failure) {
            $problem = $this->toDomainProblem($failure);
            $response = $this->projector->toRestResponse($problem, self::resolveTraceId($request), $request->getPathInfo());

            if ($failure instanceof HttpExceptionInterface) {
                foreach ($failure->getHeaders() as $name => $value) {
                    if (is_string($name) && ! $response->headers->has($name)) {
                        $response->headers->set($name, $value);
                    }
                }
            }

            return $response;
        }
    }

    #[\NoDiscard]
    public function toDomainProblem(Throwable $failure): DomainProblem
    {
        if ($failure instanceof DomainProblem) {
            return $failure;
        }
        if ($failure instanceof UploadRefusal) {
            return DocumentVaultProblems::fromUploadRefusal($failure);
        }
        if ($failure instanceof ValidationException) {
            return DocumentVaultProblems::fromCode('validation_failed', 422);
        }
        if ($failure instanceof AuthenticationException) {
            return DocumentVaultProblems::fromCode('authentication_required', 401);
        }
        if ($failure instanceof AuthorizationException) {
            return DocumentVaultProblems::fromCode('access_denied', 403);
        }
        if ($failure instanceof WireError) {
            return DocumentVaultProblems::fromCode($failure->errorCode, $failure->status, $failure->retryable, $failure->getMessage());
        }
        if ($failure instanceof NodeDeletionBlockedException) {
            $code = str_contains($failure->getMessage(), 'Reason: legal_hold_custody_unavailable.')
                ? 'legal_hold_custody_unavailable'
                : 'blocked_by_legal_hold';

            return DocumentVaultProblems::fromCode($code, 423);
        }
        if ($failure instanceof QueryException && ($failure->errorInfo[0] ?? null) === 'P0423') {
            return DocumentVaultProblems::legalHoldLocked();
        }
        if ($failure instanceof ProblemException) {
            return DocumentVaultProblems::fromCode($failure->problemCode(), $failure->httpStatus());
        }
        if ($failure instanceof HttpExceptionInterface) {
            $status = $failure->getStatusCode();
            $code = match ($status) {
                401 => 'authentication_required',
                403 => 'access_denied',
                404 => 'resource_unavailable',
                409 => 'conflict',
                412 => 'precondition_failed',
                413 => 'payload_too_large',
                415 => 'mime_not_allowed',
                422 => 'validation_failed',
                423 => 'blocked_by_legal_hold',
                425 => 'blob_scan_pending',
                503 => 'service_unavailable',
                504 => 'deadline_exceeded',
                507 => 'quota_exceeded',
                default => 'request_failed',
            };

            return DocumentVaultProblems::fromCode($code, $status, $status === 503 || $status === 504);
        }

        return new DomainProblem(
            category: ProblemCategory::Internal,
            errorCode: 'files.internal_error',
            detail: 'Unexpected DocumentVault failure.',
            retryable: false,
            previous: $failure,
        );
    }

    #[\NoDiscard]
    public function toRestResponse(Throwable $failure, Request $request): Response
    {
        return $this->projector->toRestResponse(
            $this->toDomainProblem($failure),
            self::resolveTraceId($request),
            $request->getPathInfo(),
        );
    }

    /**
     * @return array{status: int, headers: array<string, string|list<string>>, body: string, outcome: string, trace_id: string}
     */
    #[\NoDiscard]
    public function toSignedWireRejection(
        Throwable $failure,
        WireProtocol $wire,
        WireRequest $request,
        string $traceId,
    ): array {
        return $this->projector->toSignedWireRejection(
            $this->toDomainProblem($failure),
            $wire,
            $request,
            $traceId,
        );
    }

    /**
     * @return array{isError: true, structuredContent: array<string, mixed>, content: list<array{type: string, text: string}>}
     */
    #[\NoDiscard]
    public function toMcpError(Throwable $failure, string $traceId): array
    {
        return $this->projector->toMcpError($this->toDomainProblem($failure), $traceId);
    }

    private static function resolveTraceId(Request $request): string
    {
        $traceparent = $request->headers->all('traceparent');
        if (count($traceparent) === 1
            && preg_match('/\A00-([0-9a-f]{32})-[0-9a-f]{16}-[0-9a-f]{2}\z/D', $traceparent[0], $parts) === 1
            && $parts[1] !== str_repeat('0', 32)) {
            return $parts[1];
        }

        return bin2hex(random_bytes(16));
    }
}
