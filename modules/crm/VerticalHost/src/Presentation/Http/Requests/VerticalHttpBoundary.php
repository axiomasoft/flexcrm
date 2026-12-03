<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Presentation\Http\Requests;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Runtime\Http\ProblemProjector;
use FlexChassis\Runtime\Http\ProblemProjectorConfig;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\VerticalHost\Domain\Problems\VerticalHostProblems;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Packman\Modules\Exceptions\Lifecycle\InvalidStateTransitionException;
use Symfony\Component\HttpFoundation\Response;

final class VerticalHttpBoundary
{
    public function handle(Request $request, Closure $next): Response
    {
        try {
            $response = $next($request);
            $response->headers->set('Cache-Control', 'no-store');

            return $response;
        } catch (DomainProblem $error) {
            return self::project($request, $error);
        } catch (WireError $error) {
            return self::project($request, VerticalHostProblems::fromCode($error->errorCode, $error->status));
        } catch (AuthorizationException) {
            return self::project($request, VerticalHostProblems::fromCode('vertical_access_denied', 403));
        } catch (InvalidStateTransitionException) {
            return self::project($request, VerticalHostProblems::fromCode('vertical_state_conflict', 409));
        } catch (QueryException $error) {
            $problem = match ($error->errorInfo[0] ?? null) {
                '55P03', '40001', '40P01' => VerticalHostProblems::fromCode('vertical_transitioning', 503),
                '42501' => VerticalHostProblems::fromCode('vertical_access_denied', 403),
                default => VerticalHostProblems::fromCode('vertical_unavailable', 503),
            };

            return self::project($request, $problem);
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
