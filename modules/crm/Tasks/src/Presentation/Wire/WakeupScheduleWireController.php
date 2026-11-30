<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Presentation\Wire;

use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResponse;
use FlexCrm\Modules\Tasks\Application\Wakeup\WakeupWireCommandPort;
use FlexCrm\Modules\Tasks\Infrastructure\Wakeup\WakeupTenantSelection;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Data\Context\Selection;
use Tenant\Exceptions\Context\ContextDenied;
use Tenant\Exceptions\Context\ContextUnavailable;

final readonly class WakeupScheduleWireController
{
    public const string PATH = '/internal/v1/tasks/wakeups/schedule';
    public const string OPERATION = 'crm.tasks.schedule_wakeup';

    public function __construct(
        private WireProtocol $wire,
        private WireClient $client,
        private WakeupTenantSelection $selection,
        private WakeupWireCommandPort $commands,
    ) {}

    public static function matches(Request $request): bool
    {
        return $request->isMethod('POST') && $request->getPathInfo() === self::PATH;
    }

    public function admit(Request $request): Selection
    {
        try {
            $this->client->refuseInsideTransaction();
            if (strlen($request->getContent()) > 32768) {
                throw new WireError('payload_too_large', 413, 'Wakeup Wire input exceeds 32 KiB.');
            }
            $headers = $request->headers->all();
            $name = strtolower($this->wire->headers->signature());
            if ($name !== 'flexcrm-signature' && isset($headers['flexcrm-signature'])) {
                $signature = $headers['flexcrm-signature'];
                if (count($signature) !== 1 || (isset($headers[$name]) && $headers[$name] !== $signature)) {
                    throw new WireError('invalid_signature', 401, 'Conflicting Wire signatures.');
                }
                $headers[$name] = $signature;
            }
            $call = $this->wire->verifyRequest(
                new WireRequest($request->method(), $request->getPathInfo(), $headers, $request->getContent()),
                new WireOperation(self::OPERATION, 'POST', self::PATH),
            );
            $ctx = $call->context;
            if ($ctx->issuerCell !== 'comms' || $ctx->companyMode->isSystem()
                || $ctx->companyId === null || $ctx->activeRoleId === null || $ctx->activeRoleSlug === null) {
                throw new WireError('issuer_forbidden', 403, 'Wakeup scheduling requires admitted comms company scope.');
            }
            $selection = $this->selection->resolve($ctx->accountId, [
                'companyId' => $ctx->companyId, 'companyMode' => $ctx->companyMode->value,
                'activeRoleId' => $ctx->activeRoleId, 'activeRoleSlug' => $ctx->activeRoleSlug,
                'orgEpoch' => (string) $ctx->orgEpoch, 'actorId' => $ctx->actorId,
            ], $ctx->incarnation);
            $request->attributes->set(self::class, $call);

            return $selection;
        } catch (WireError $error) {
            throw new HttpResponseException($this->response($this->wire->badRequest($error)));
        } catch (ContextDenied) {
            throw new HttpResponseException($this->response($this->wire->badRequest(
                new WireError('tenant_scope_mismatch', 403, 'Wire claims do not match the admitted runtime scope.'),
            )));
        } catch (ContextUnavailable) {
            throw new HttpResponseException($this->response($this->wire->badRequest(self::unavailable())));
        }
    }

    public function __invoke(Request $request): Response
    {
        $call = $request->attributes->get(self::class);
        if (!$call instanceof WireCall) {
            return $this->response($this->wire->badRequest(new WireError('scope_required', 403, 'Wakeup Wire admission is required.')));
        }

        try {
            $this->client->refuseInsideTransaction();
            $result = $this->commands->apply($call);
        } catch (WireError $error) {
            $result = $this->wire->failure($error, $call->traceparent);
        } catch (QueryException $error) {
            $result = $this->wire->failure(($error->errorInfo[0] ?? null) === '57014'
                ? WireDeadlineBudget::exceeded() : self::unavailable(), $call->traceparent);
        }

        return $this->response($this->wire->response($call, $result));
    }

    private function response(WireResponse $response): Response
    {
        return new Response($response->body, $response->status, $response->headers);
    }

    private static function unavailable(): WireError
    {
        return new WireError('wakeup_unavailable', 503, 'Wakeup scheduling is temporarily unavailable.', true);
    }
}
