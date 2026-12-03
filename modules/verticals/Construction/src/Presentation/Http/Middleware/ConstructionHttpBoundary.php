<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Presentation\Http\Middleware;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Runtime\Http\ProblemProjector;
use FlexChassis\Runtime\Http\ProblemProjectorConfig;
use FlexChassis\Wire\WireError;
use FlexCrm\Verticals\Construction\Domain\Problems\ConstructionProblems;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Translates Construction vertical boundary exceptions into DomainProblem and renders via ProblemProjector.
 */
final class ConstructionHttpBoundary
{
    public function handle(Request $request, Closure $next): Response
    {
        try {
            $response = $next($request);
            $response->headers->set('Cache-Control', 'no-store');

            return $response;
        } catch (DomainProblem $problem) {
            return self::project($request, $problem);
        } catch (QueryException $error) {
            return self::project(
                $request,
                ConstructionProblems::databaseProblem((string) ($error->errorInfo[0] ?? ''), (string) ($error->errorInfo[2] ?? '')),
            );
        } catch (AuthorizationException) {
            return self::project($request, ConstructionProblems::fromCode('construction_access_denied', 403));
        } catch (WireError $error) {
            return self::project($request, ConstructionProblems::fromCode($error->errorCode, $error->status));
        } catch (HttpExceptionInterface $error) {
            return self::project($request, ConstructionProblems::fromCode('construction_request_failed', $error->getStatusCode()));
        }
    }

    private static function project(Request $request, DomainProblem $problem): Response
    {
        $trace = $request->headers->get('traceparent');
        $traceId = is_string($trace) && preg_match('/\A00-([a-f0-9]{32})-[a-f0-9]{16}-[a-f0-9]{2}\z/', $trace, $m) === 1
            ? $m[1]
            : bin2hex(random_bytes(16));

        return (new ProblemProjector(new ProblemProjectorConfig(errorUrnPrefix: 'urn:flexcrm:error:')))
            ->toRestResponse($problem, $traceId, $request->getPathInfo());
    }
}
