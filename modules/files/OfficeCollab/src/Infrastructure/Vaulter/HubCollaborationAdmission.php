<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\Vaulter;

use Closure;
use FlexChassis\Wire\Jcs\JsonObject;
use FlexChassis\Wire\Jcs\StreamingJsonLexer;
use FlexCrm\Modules\OfficeCollab\Application\Webhook\Actions\RecheckHubSessionsAction;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\StalePermissionVersion;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Validation\ValidationException;
use JsonException;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Response;
use Vaulter\Collaboration\CollaborationCallResolver;
use Vaulter\Collaboration\Exceptions\CollaborationPermissionsStaleException;
use Vaulter\Collaboration\Http\Middleware\LimitHubAppend;
use Vaulter\Collaboration\Http\Support\HubProtocol;

/** Resolve the signed hub request before opening a tenant SQL transaction. */
final readonly class HubCollaborationAdmission
{
    public function __construct(
        private CollaborationCallResolver $signatures,
        private LimitHubAppend $limits,
        private ThrottleRequests $throttle,
        private HubCollaborationDispatch $dispatch,
        private RecheckHubSessionsAction $recheck,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route()?->getName();
        $prefix = 'vaulter.v1.collaboration.hub.';
        if (!is_string($route) || !str_starts_with($route, $prefix)) {
            return $next($request);
        }
        $operation = substr($route, strlen($prefix));
        $limit = match ($operation) {
            'append', 'commands.settle' => LimitHubAppend::APPEND,
            'checkpoint' => LimitHubAppend::CHECKPOINT,
            default => null,
        };

        return $this->throttle->handle($request,
            fn () => $this->limits->handle($request, fn () => $this->admit($request, $operation), $limit),
            'vaulter-public',
        );
    }

    private function admit(Request $request, string $operation): Response
    {
        HubProtocol::require($request);
        if (!$this->signatures->verifyHub(
            $request->header(CollaborationCallResolver::TIMESTAMP_HEADER),
            $request->header(CollaborationCallResolver::SIGNATURE_HEADER),
            $request->getContent(),
        )) {
            throw new AuthenticationException('Invalid collaboration hub request signature.');
        }
        try {
            if (!(StreamingJsonLexer::scan($request->getContent()) instanceof JsonObject)) {
                throw new JsonException('A JSON object is required.');
            }
            $input = json_decode($request->getContent(), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw ValidationException::withMessages(['body' => ['Invalid signed collaboration request.']]);
        }
        if (!$request->isJson()) {
            throw ValidationException::withMessages(['body' => ['The signed collaboration request must use JSON.']]);
        }
        $request->query->replace([]);
        $request->setJson(new InputBag($input));
        try {
            if ($operation === 'recheck') {
                return HubProtocol::mark(new JsonResponse(['results' => $this->recheck->execute($input['connections'] ?? null)]));
            }

            return $this->dispatch->execute($request, $operation);
        } catch (StalePermissionVersion|CollaborationPermissionsStaleException) {
            return HubProtocol::mark(new JsonResponse([
                'type' => 'about:blank', 'title' => 'Stale permission version', 'status' => 409,
                'code' => 'STALE_PERMISSION_VERSION',
            ], 409, ['Content-Type' => 'application/problem+json']));
        }
    }
}
