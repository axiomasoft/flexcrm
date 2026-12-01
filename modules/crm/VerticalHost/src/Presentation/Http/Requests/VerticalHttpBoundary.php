<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Presentation\Http\Requests;

use Closure;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\VerticalHost\Domain\VerticalPurgeHoldException;
use FlexCrm\Modules\VerticalHost\Presentation\Http\Resources\VerticalProblem;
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
        } catch (VerticalPurgeHoldException) {
            return VerticalProblem::response(423, 'vertical_legal_hold');
        } catch (WireError $error) {
            return VerticalProblem::response($error->status, $error->errorCode);
        } catch (AuthorizationException) {
            return VerticalProblem::response(403, 'vertical_access_denied');
        } catch (InvalidStateTransitionException) {
            return VerticalProblem::response(409, 'vertical_state_conflict');
        } catch (QueryException $error) {
            return match ($error->errorInfo[0] ?? null) {
                '55P03', '40001', '40P01' => VerticalProblem::response(503, 'vertical_transitioning'),
                '42501' => VerticalProblem::response(403, 'vertical_access_denied'),
                default => VerticalProblem::response(503, 'vertical_unavailable'),
            };
        }
    }
}
