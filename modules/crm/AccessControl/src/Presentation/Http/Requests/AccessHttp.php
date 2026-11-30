<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Presentation\Http\Requests;

use Closure;
use FlexCrm\Modules\AccessControl\Application\Data\AccessEvaluationContext;
use FlexCrm\Modules\AccessControl\Application\Data\RoleMutationCommand;
use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;
use FlexCrm\Modules\AccessControl\Infrastructure\AzGuard\FlexCrmAccessContext;
use FlexCrm\Modules\AccessControl\Infrastructure\Http\AccessCommandFactory;
use FlexCrm\Modules\AccessControl\Presentation\Http\AccessProblemRenderer;
use FlexCrm\Modules\OrgStructure\Contracts\AccessProofContract;
use FlexCrm\Modules\OrgStructure\Contracts\HttpProblemException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final readonly class AccessHttp
{
    public function __construct(private AccessCommandFactory $factory) {}

    public function handle(Request $request, Closure $next): Response
    {
        try {
            return $next($request);
        } catch (Throwable $error) {
            $problem = $this->factory->mapException($error);
            if ($problem === null) {
                throw $error;
            }

            return AccessProblemRenderer::render($request, $problem['error_code'], $problem['status'], $problem['retryable']);
        }
    }

    public static function proof(Request $request): AccessProofContract
    {
        $proof = $request->attributes->get(AccessProofContract::REQUEST_ATTRIBUTE);
        if (!$proof instanceof AccessProofContract) {
            throw new HttpProblemException('unauthenticated', 401);
        }

        return $proof;
    }

    public static function sessionKey(AccessProofContract $proof): string
    {
        $key = $proof->sessionKey();
        if ($proof->principalType() !== 'spa' || $proof->actorId() !== $proof->principalId()
            || !is_string($key) || preg_match('/\A[a-f0-9]{64}\z/', $key) !== 1) {
            throw new HttpProblemException('interactive_session_required', 403);
        }

        return $key;
    }

    public static function traceparent(Request $request): ?string
    {
        $value = $request->header('traceparent');

        return is_string($value) && preg_match('/\A00-(?!0{32})[0-9a-f]{32}-(?!0{16})[0-9a-f]{16}-[0-9a-f]{2}\z/', $value) === 1
            ? $value
            : null;
    }

    public static function selectionHeader(Request $request, string $name, string $alias): ?string
    {
        $values = [...$request->headers->all($name), ...$request->headers->all($alias)];
        if ($values === []) {
            return null;
        }
        if (count($request->headers->all($name)) > 1 || count($request->headers->all($alias)) > 1
            || count(array_unique($values)) > 1 || preg_match(AccessRequestReader::UUID_V7, $values[0]) !== 1) {
            throw new HttpProblemException('active_role_mismatch', 409);
        }

        return $values[0];
    }

    public function decisionContext(AccessProofContract $proof): AccessEvaluationContext
    {
        return $this->factory->buildDecisionContext($proof);
    }

    /** @return array{string, string, string, int, string, list<string>} */
    public static function principal(Request $request, AccessProofContract $proof): array
    {
        $sessionKey = $proof->sessionKey();
        if ($proof->sessionEpoch() < 1 || !is_string($sessionKey) || preg_match('/\A[a-f0-9]{64}\z/', $sessionKey) !== 1
            || ($proof->principalType() !== 'api_key' && $proof->principalId() !== $proof->actorId())
            || $request->attributes->has(FlexCrmAccessContext::class.'.delegation')) {
            throw new HttpProblemException('role_inactive', 403);
        }
        $channel = match ($proof->principalType()) {
            'spa' => 'web_session',
            'api_key' => 'api_key',
            'assertion' => 'oauth_token',
        };
        $permissions = array_values(array_filter($proof->effectivePermissions(), $proof->allows(...)));

        return [
            $proof->principalType() === 'api_key' ? 'api_key' : 'user',
            $proof->principalId(),
            $sessionKey,
            $proof->sessionEpoch(),
            $channel,
            $permissions,
        ];
    }

    public function command(Request $request, PreparedAuthorization $auth): RoleMutationCommand
    {
        return $this->factory->buildMutationCommand(
            $request,
            self::proof($request),
            $auth,
            AccessRequestReader::body($request),
            AccessRequestReader::key($request),
            self::traceparent($request),
        );
    }
}
