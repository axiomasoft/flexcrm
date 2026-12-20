<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Infrastructure\Vaulter;

use Closure;
use FlexChassis\Wire\Jcs\JsonObject;
use FlexChassis\Wire\Jcs\StreamingJsonLexer;
use FlexCrm\Modules\Collab\Application\Webhook\Actions\RecheckHubSessionsAction;
use FlexCrm\Modules\Collab\Domain\Revocation\StalePermissionVersion;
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
    public const string PREVERIFIED_HMAC_ATTR = self::class.'.preverified_hmac';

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
            'vaulter-collab-hub',
        );
    }

    private function admit(Request $request, string $operation): Response
    {
        HubProtocol::require($request);
        $ts = $request->header(CollaborationCallResolver::TIMESTAMP_HEADER);
        $sig = $request->header(CollaborationCallResolver::SIGNATURE_HEADER);
        $rawBody = $request->getContent();
        $preverified = $request->attributes->get(self::PREVERIFIED_HMAC_ATTR);
        $request->attributes->remove(self::PREVERIFIED_HMAC_ATTR);
        $expected = hash('sha256', ($ts ?? '')."\n".($sig ?? '')."\n".$rawBody);
        if ((!is_string($preverified) || !hash_equals($preverified, $expected))
            && !$this->signatures->verifyHub($ts, $sig, $rawBody)) {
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
