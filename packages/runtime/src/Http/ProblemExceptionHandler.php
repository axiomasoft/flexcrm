<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Http;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\FieldViolation;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Runtime\Tenancy\RecoveryGenerationFence;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tenant\Exceptions\Context\ContextDenied;
use Tenant\Exceptions\Context\ContextUnavailable;
use Tenant\Exceptions\Context\ScopeRequired;
use Tenant\Exceptions\Verification\BindingMismatch;
use Tenant\Exceptions\Verification\StaleIncarnation;
use Tenant\Exceptions\Verification\StaleRoute;
use Throwable;

/**
 * Converts every Throwable into a DomainProblem and renders it through ProblemProjector.
 *
 * Anything that is not already a DomainProblem becomes a canned problem: raw exception
 * messages, SQL, credentials and stack traces are never copied into the response.
 */
final readonly class ProblemExceptionHandler
{
    private const string TRACEPARENT_PATTERN = '/\A00-(?!0{32}-)([0-9a-f]{32})-(?!0{16}-)[0-9a-f]{16}-[0-9a-f]{2}\z/';

    public const string WIRE_EXECUTION_PHASE_ATTRIBUTE = 'flex_chassis.wire_execution_phase';

    public const string WIRE_PHASE_PRE_DISPATCH = 'pre_dispatch';

    public const string WIRE_PHASE_TX0 = 'tx0';

    public const string WIRE_PHASE_PRE_COMMIT = 'pre_commit';

    public const string WIRE_PHASE_TX1_ROLLED_BACK = 'tx1_rolled_back';

    public const string WIRE_PHASE_READ_ONLY = 'read_only';

    public const string WIRE_PHASE_TX0_POST = 'tx0_post';

    public const string WIRE_PHASE_POST_COMMIT = 'post_commit';

    /** @var array<string, true> */
    private const array UNCOMMITTED_WIRE_PHASES = [
        self::WIRE_PHASE_PRE_DISPATCH => true,
        self::WIRE_PHASE_TX0 => true,
        self::WIRE_PHASE_PRE_COMMIT => true,
        self::WIRE_PHASE_TX1_ROLLED_BACK => true,
        self::WIRE_PHASE_READ_ONLY => true,
    ];

    /**
     * @param null|WireProtocol|(Closure(): ?WireProtocol) $wire
     */
    public function __construct(
        private ProblemProjector $projector,
        private string $problemTypePrefix = 'urn:chassis:error:',
        private ?LoggerInterface $logger = null,
        private null|WireProtocol|Closure $wire = null,
    ) {}

    /**
     * Installs the handler as the catch-all HTTP renderer of a Laravel application.
     *
     * @param \Closure(): self $resolve Lazily resolves the shared handler from the container.
     */
    public static function register(Exceptions $exceptions, \Closure $resolve): void
    {
        $exceptions->render(static fn (Throwable $failure, Request $request): Response => $resolve()->render($failure, $request));
    }

    #[\NoDiscard]
    public function toProblem(Throwable $failure): DomainProblem
    {
        if ($failure instanceof DomainProblem) {
            return $failure;
        }

        if ($failure instanceof ValidationException) {
            $violations = [];
            foreach ($failure->errors() as $field => $messages) {
                $pointer = '/'.str_replace(['~', '/', '.'], ['~0', '~1', '/'], (string) $field);
                foreach ((array) $messages as $message) {
                    $violations[] = new FieldViolation($pointer, 'invalid', is_string($message) ? $message : 'Invalid value.');
                }
            }

            return new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'protocol.validation_failed',
                detail: 'The request payload failed validation.',
                violations: $violations,
                retryable: false,
                previous: $failure,
            );
        }

        if ($failure instanceof AuthenticationException) {
            return self::fromHttpStatus(401, $failure);
        }

        if ($failure instanceof RecoveryGenerationFence) {
            return new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'tenancy.fenced_recovery_generation',
                detail: 'Tenant database recovery generation is fenced; retry after route refresh.',
                retryable: true,
                previous: $failure,
            );
        }

        if ($failure instanceof ContextDenied || $failure instanceof ScopeRequired) {
            return new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'tenancy.context_denied',
                detail: 'A valid tenant isolation context is required for this request.',
                retryable: false,
                previous: $failure,
            );
        }

        if ($failure instanceof BindingMismatch
            || $failure instanceof StaleIncarnation
            || $failure instanceof StaleRoute
            || $failure instanceof ContextUnavailable) {
            return new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'tenancy.binding_unavailable',
                detail: 'Tenant routing or database binding could not be verified.',
                retryable: true,
                previous: $failure,
            );
        }

        if ($failure instanceof HttpExceptionInterface) {
            return self::fromHttpStatus(
                $failure->getStatusCode(),
                $failure,
                self::extractRetryAfterSeconds($failure->getHeaders()),
            );
        }

        return new DomainProblem(
            category: ProblemCategory::Internal,
            errorCode: 'internal.unexpected_error',
            detail: 'An unexpected error occurred.',
            retryable: false,
            previous: $failure,
        );
    }

    /**
     * Records the current Wire execution phase on the HTTP request so exception rendering
     * only signs `not_applied` when no mutation could have committed.
     */
    public static function setWireExecutionPhase(Request $request, string $phase): void
    {
        $request->attributes->set(self::WIRE_EXECUTION_PHASE_ATTRIBUTE, $phase);
    }

    #[\NoDiscard]
    public function render(Throwable $failure, ?Request $request = null): Response
    {
        if ($failure instanceof HttpResponseException) {
            return $failure->getResponse();
        }

        $isWire = self::isWireRequest($request);
        $isMcp = ! $isWire && self::isMcpRequest($request);

        if (! $isWire && ! $isMcp) {
            $tenancy = ContextRequestBoundaryMiddleware::renderTenancyFailure($failure, $request, $this->problemTypePrefix);
            if ($tenancy !== null) {
                return $tenancy;
            }
        }

        $problem = $this->toProblem($failure);
        if ($problem->httpStatus() >= 500) {
            $this->logger?->error('Unhandled request failure rendered as problem document.', [
                'error_code' => $problem->errorCode,
                'exception_class' => $failure::class,
            ]);
        }

        $traceId = self::traceId($request);
        if ($isWire && $request !== null && self::isUncommittedWirePhase($request)) {
            $wire = $this->resolveWireProtocol();
            if ($wire === null) {
                throw new RuntimeException('WireProtocol is required to project Wire error responses.');
            }
            $signed = $this->projector->toSignedWireRejection(
                $problem,
                $wire,
                new WireRequest($request->method(), $request->getPathInfo(), self::wireHeaders($request), (string) $request->getContent()),
                $traceId,
            );
            $response = new Response($signed['body'], $signed['status'], $signed['headers']);
        } elseif ($isMcp) {
            $headers = ['Cache-Control' => 'no-store'];
            if ($problem->retryAfterSeconds !== null) {
                $headers['Retry-After'] = (string) max(0, $problem->retryAfterSeconds);
            }
            $response = new JsonResponse(
                data: $this->projector->toMcpError($problem, $traceId),
                status: $problem->httpStatus(),
                headers: $headers,
                options: JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            );
        } else {
            $response = $this->projector->toRestResponse($problem, $traceId, $request?->getPathInfo());
        }

        if ($failure instanceof HttpExceptionInterface) {
            self::applyHttpExceptionHeaders($response, $failure);
        }

        return $response;
    }

    private static function fromHttpStatus(int $status, Throwable $previous, ?int $retryAfterSeconds = null): DomainProblem
    {
        [$category, $code, $detail] = match (true) {
            $status === 400 => [ProblemCategory::Validation, 'protocol.bad_request', 'The request is malformed.'],
            $status === 401 => [ProblemCategory::Authentication, 'auth.unauthenticated', 'Authentication is required.'],
            $status === 403 => [ProblemCategory::Authorization, 'auth.forbidden', 'The action is not permitted.'],
            $status === 404 => [ProblemCategory::NotFound, 'http.resource_not_found', 'The requested resource was not found.'],
            $status === 405 => [ProblemCategory::Validation, 'http.method_not_allowed', 'The HTTP method is not allowed.'],
            $status === 409 => [ProblemCategory::Conflict, 'http.conflict', 'The request conflicts with the current state.'],
            $status === 412 => [ProblemCategory::PreconditionFailed, 'http.precondition_failed', 'A request precondition failed.'],
            $status === 413 => [ProblemCategory::Validation, 'protocol.payload_too_large', 'The request payload is too large.'],
            $status === 415 => [ProblemCategory::Validation, 'protocol.unsupported_media_type', 'The media type is not supported.'],
            $status === 422 => [ProblemCategory::Validation, 'protocol.unprocessable', 'The request could not be processed.'],
            $status === 429 => [ProblemCategory::RateLimited, 'http.rate_limited', 'Too many requests.'],
            $status === 502 => [ProblemCategory::Unavailable, 'http.bad_gateway', 'An upstream service returned an invalid response.'],
            $status === 503 => [ProblemCategory::Unavailable, 'http.unavailable', 'The service is temporarily unavailable.'],
            $status === 504 => [ProblemCategory::Timeout, 'http.gateway_timeout', 'The upstream request timed out.'],
            $status >= 400 && $status < 500 => [ProblemCategory::Validation, 'http.client_error', 'The request was rejected.'],
            default => [ProblemCategory::Internal, 'internal.unexpected_error', 'An unexpected error occurred.'],
        };
        $override = $status >= 400 && $status <= 599 && $status !== $category->defaultHttpStatus() ? $status : null;

        return new DomainProblem(
            category: $category,
            errorCode: $code,
            detail: $detail,
            httpStatusOverride: $override,
            retryAfterSeconds: $retryAfterSeconds,
            previous: $previous,
        );
    }

    private function resolveWireProtocol(): ?WireProtocol
    {
        return $this->wire instanceof Closure ? ($this->wire)() : $this->wire;
    }

    private static function isUncommittedWirePhase(Request $request): bool
    {
        $phase = $request->attributes->get(self::WIRE_EXECUTION_PHASE_ATTRIBUTE);
        if (! is_string($phase)) {
            return false;
        }

        return isset(self::UNCOMMITTED_WIRE_PHASES[strtolower(trim($phase))]);
    }

    private static function isWireRequest(?Request $request): bool
    {
        if ($request === null) {
            return false;
        }
        $path = $request->getPathInfo();

        return $path === '/internal/v1' || str_starts_with($path, '/internal/v1/');
    }

    private static function isMcpRequest(?Request $request): bool
    {
        if ($request === null) {
            return false;
        }
        $path = $request->getPathInfo();

        return $path === '/mcp' || str_starts_with($path, '/mcp/');
    }

    /**
     * @return array<string, list<string>>
     */
    private static function wireHeaders(Request $request): array
    {
        $normalized = [];
        foreach ($request->headers->all() as $name => $values) {
            $items = array_values(array_filter(
                $values,
                static fn (?string $item): bool => $item !== null,
            ));
            if ($items !== []) {
                $normalized[(string) $name] = $items;
            }
        }

        return $normalized;
    }

    /**
     * @param array<array-key, mixed> $headers
     */
    private static function extractRetryAfterSeconds(array $headers): ?int
    {
        foreach ($headers as $name => $value) {
            if (! is_string($name) || strcasecmp($name, 'Retry-After') !== 0) {
                continue;
            }
            $scalar = is_array($value) ? ($value[0] ?? null) : $value;
            if (is_int($scalar) && $scalar >= 0) {
                return $scalar;
            }
            if (is_string($scalar) && preg_match('/\A(?:0|[1-9][0-9]*)\z/', trim($scalar)) === 1) {
                return (int) trim($scalar);
            }
        }

        return null;
    }

    private static function applyHttpExceptionHeaders(Response $response, HttpExceptionInterface $failure): void
    {
        foreach ($failure->getHeaders() as $name => $value) {
            if (! is_string($name) || $name === '') {
                continue;
            }
            $lower = strtolower($name);
            if ($lower === 'content-type' || $lower === 'cache-control' || $lower === 'set-cookie'
                || $response->headers->has($name)) {
                continue;
            }
            if (is_array($value)) {
                $values = array_values(array_filter(
                    array_map(static fn (mixed $item): string => is_scalar($item) ? (string) $item : '', $value),
                    static fn (string $item): bool => $item !== '',
                ));
                if ($values !== []) {
                    $response->headers->set($name, $values);
                }
            } elseif (is_scalar($value) && (string) $value !== '') {
                $response->headers->set($name, (string) $value);
            }
        }
    }

    private static function traceId(?Request $request): string
    {
        $traceparent = $request?->headers->get('Traceparent');
        if (is_string($traceparent) && preg_match(self::TRACEPARENT_PATTERN, $traceparent, $match) === 1) {
            return $match[1];
        }

        return bin2hex(random_bytes(16));
    }
}
