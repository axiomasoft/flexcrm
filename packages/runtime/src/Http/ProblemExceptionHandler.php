<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Http;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\FieldViolation;
use FlexChassis\Kernel\Problem\ProblemCategory;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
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

    public function __construct(
        private ProblemProjector $projector,
        private string $problemTypePrefix = 'urn:chassis:error:',
        private ?LoggerInterface $logger = null,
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

        if ($failure instanceof HttpExceptionInterface) {
            return self::fromHttpStatus($failure->getStatusCode(), $failure);
        }

        return new DomainProblem(
            category: ProblemCategory::Internal,
            errorCode: 'internal.unexpected_error',
            detail: 'An unexpected error occurred.',
            retryable: false,
            previous: $failure,
        );
    }

    #[\NoDiscard]
    public function render(Throwable $failure, ?Request $request = null): Response
    {
        if ($failure instanceof HttpResponseException) {
            return $failure->getResponse();
        }

        $tenancy = ContextRequestBoundaryMiddleware::renderTenancyFailure($failure, $request, $this->problemTypePrefix);
        if ($tenancy !== null) {
            return $tenancy;
        }

        $problem = $this->toProblem($failure);
        if ($problem->httpStatus() >= 500) {
            $this->logger?->error('Unhandled request failure rendered as problem document.', [
                'error_code' => $problem->errorCode,
                'exception_class' => $failure::class,
            ]);
        }

        return $this->projector->toRestResponse($problem, self::traceId($request), $request?->getPathInfo());
    }

    private static function fromHttpStatus(int $status, Throwable $previous): DomainProblem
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
            $status === 503 => [ProblemCategory::Unavailable, 'http.unavailable', 'The service is temporarily unavailable.'],
            $status >= 400 && $status < 500 => [ProblemCategory::Validation, 'http.client_error', 'The request was rejected.'],
            default => [ProblemCategory::Internal, 'internal.unexpected_error', 'An unexpected error occurred.'],
        };
        $override = $status >= 400 && $status <= 599 && $status !== $category->defaultHttpStatus() ? $status : null;
        if ($category === ProblemCategory::Internal) {
            $override = null;
        }

        return new DomainProblem(
            category: $category,
            errorCode: $code,
            detail: $detail,
            httpStatusOverride: $override,
            previous: $previous,
        );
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
