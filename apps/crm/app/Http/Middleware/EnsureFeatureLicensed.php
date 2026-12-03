<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use FlexChassis\Kernel\Entitlements\RequiresEntitlement;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Runtime\Http\ProblemProjector;
use FlexChassis\Runtime\Http\ProblemProjectorConfig;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use ReflectionClass;
use ReflectionFunction;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\Response;

final readonly class EnsureFeatureLicensed
{
    public function __construct(private TariffGatePort $gate) {}

    public function handle(Request $request, Closure $next): Response
    {
        $requirements = $this->requirements($request->route());
        if ($requirements === []) {
            return $next($request);
        }
        $scope = $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE);
        if (!$scope instanceof AccessProof) {
            return self::project($request, OrganizationProblems::fromCode('entitlement_unverifiable', 403));
        }

        return $this->gate->withinRequest(function (TariffGatePort $gate) use ($scope, $requirements, $request, $next): Response {
            $stale = false;
            foreach ($requirements as $requirement) {
                try {
                    $decision = $gate->requireFeature(
                        $scope->accountId(), $requirement->featureKey, !$request->isMethodSafe(), $scope->policyEpoch(),
                    );
                    $stale = $stale || $decision->stale;
                } catch (WireError $error) {
                    $response = self::project($request, OrganizationProblems::fromCode($error->errorCode, $error->status, $error->retryable));
                    if ($error->errorCode === 'tariff_feature_disabled' && $response instanceof JsonResponse) {
                        $response->setData($response->getData(true) + [
                            'feature_key' => $requirement->featureKey,
                            'upgrade_hint' => 'Choose a plan or slot that includes this feature.',
                            'required_slot' => $requirement->requiredSlot ?? $this->slotFor($requirement->featureKey),
                        ]);
                    }

                    return $response;
                }
            }
            $response = $next($request);
            if ($stale) {
                $response->headers->set('X-Entitlement-Cache-State', 'stale');
            }

            return $response;
        });
    }

    /** @return list<RequiresEntitlement> */
    private function requirements(?Route $route): array
    {
        $controller = $route?->getControllerClass();
        if ($controller !== null) {
            $attributes = [
                ...(new ReflectionClass($controller))->getAttributes(RequiresEntitlement::class),
                ...(new ReflectionMethod($controller, $route->getActionMethod()))->getAttributes(RequiresEntitlement::class),
            ];
        } else {
            $action = $route?->getAction('uses');
            $attributes = $action instanceof Closure ? (new ReflectionFunction($action))->getAttributes(RequiresEntitlement::class) : [];
        }

        return array_map(static fn ($attribute): RequiresEntitlement => $attribute->newInstance(), $attributes);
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

    private function slotFor(string $feature): string
    {
        $parts = explode('.', $feature);

        return $parts[0] === 'vert' && count($parts) > 2 ? 'app:'.$parts[1] : 'base:plan';
    }
}
