<?php

declare(strict_types=1);

namespace App\Operations;

use Flex\Kernel\Entitlements\TariffGatePort;
use Flex\Kernel\Problem\DomainProblem;
use Flex\Kernel\Problem\ProblemCategory;
use Flex\Runtime\Http\ProblemProjector;
use Flex\Runtime\Operations\OperationChannel;
use Flex\Runtime\Operations\OperationPipeline;
use Flex\Runtime\Operations\OperationRequestEnvelope;
use Flex\Wire\WireError;
use Flex\Sdk\Operations\OperationContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class RestOperationController
{
    public function __invoke(Request $request, CrmOperationHost $host, OperationPipeline $pipeline, ProblemProjector $problems, TariffGatePort $tariff): Response
    {
        $spec = $host->spec((string) $request->route()?->getName());
        $trace = (string) $request->headers->get('traceparent');
        if (preg_match('/\A00-(?!0{32}-)[a-f0-9]{32}-(?!0{16}-)[a-f0-9]{16}-[a-f0-9]{2}\z/', $trace) !== 1) {
            $trace = '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-00';
        }
        $traceId = substr($trace, 3, 32);
        $deadline = hrtime(true) + $spec->defaultTimeoutMs * 1_000_000;
        try {
            $host->admit();
            $keys = $request->headers->all('Idempotency-Key');
            $key = $keys[0] ?? null;
            if (count($keys) > 1 || ($key !== null && !OperationContext::isValidIdempotencyKey($key))) {
                throw new DomainProblem(ProblemCategory::Validation, 'protocol.invalid_idempotency_key', 'Invalid Idempotency-Key header.', httpStatusOverride: 400);
            }
            if ($request->query->count() !== 0 || !$request->isJson()) {
                throw new DomainProblem(ProblemCategory::Validation, 'protocol.invalid_input', 'A JSON request body is required.');
            }
            $envelope = new OperationRequestEnvelope(
                OperationChannel::REST, $request->getContent(), $request->route()?->parameters() ?? [], [],
                ['traceparent' => $trace], $traceId, $deadline, $key,
            );
            $result = $tariff->withinRequest(fn () => $pipeline->execute($spec, $envelope));
            return new JsonResponse($result->payload, $result->httpStatus, $result->headers);
        } catch (WireError $error) {
            // The transport accepts longer identifiers and multiple dots. Never
            // let an invalid domain code mask the original admission failure.
            $code = str_contains($error->errorCode, '.') ? $error->errorCode : 'access.'.$error->errorCode;
            if (preg_match(DomainProblem::ERROR_CODE_PATTERN, $code) !== 1) {
                $code = 'access.admission_failed';
            }

            $problem = new DomainProblem(match ($error->status) {
                400, 422 => ProblemCategory::Validation,
                401 => ProblemCategory::Authentication,
                402 => ProblemCategory::EntitlementRequired,
                403 => ProblemCategory::Authorization,
                404 => ProblemCategory::NotFound,
                409 => ProblemCategory::Conflict,
                412 => ProblemCategory::PreconditionFailed,
                429 => ProblemCategory::RateLimited,
                503 => ProblemCategory::Unavailable,
                504 => ProblemCategory::Timeout,
                default => ProblemCategory::Internal,
            }, $code, 'The operation could not be admitted.', retryable: $error->retryable,
                httpStatusOverride: $error->status, retryAfterSeconds: $error->retryAfter, previous: $error);
            return $problems->toRestResponse($problem, $traceId, $request->getPathInfo());
        } catch (DomainProblem $problem) {
            return $problems->toRestResponse($problem, $traceId, $request->getPathInfo());
        }
    }
}
