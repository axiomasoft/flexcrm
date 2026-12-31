<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Presentation\Wire;

use FlexCMS\Kernel\Database\TenantBindingMismatchException;
use FlexCMS\Kernel\Entitlements\TariffGatePort;
use FlexCMS\Kernel\Identifiers\UuidV7;
use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCMS\Kernel\Scope\{SchemaSearchPath, ScopeContext, ScopeMode, TenantBindingExpectation};
use FlexCMS\Runtime\Tenancy\CellHttpTenantAdmission;
use FlexCMS\Wire\Server\{WireCall, WireCommandStore, WireReplayRace};
use FlexCMS\Wire\{WireError, WireProtocol, WireResult};
use FlexCrm\Modules\Messenger\Application\Actions\EnsureProjectSpaceAction;
use FlexCrm\Modules\Messenger\Application\Dto\EnsureProjectSpaceInput;
use FlexCrm\Modules\Messenger\Application\Pipeline\ValidateTariffEntitlementStage;
use FlexCrm\Modules\Messenger\Application\Ports\{ChannelRepository, MessengerTransaction};
use FlexCrm\Modules\Messenger\MessengerModuleManifest;
use FlexCMS\Sdk\Operations\OperationContext;
use FlexCMS\Sdk\ValueObjects\UuidV7 as SdkUuid;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use PDOException;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Data\Context\Selection;

final readonly class ApplyProjectFenceHandler
{
    public const string PATH = '/internal/v1/messenger/projects/fence';
    public const string OPERATION = 'messenger.projects.fence';

    public function __construct(
        private MessengerTransaction $transactions,
        private EnsureProjectSpaceAction $ensure,
        private ChannelRepository $channels,
        private TariffGatePort $tariff,
    ) {}

    public function __invoke(Request $request): Response
    {
        $wire = $request->attributes->get(WireProtocol::class);
        $call = $request->attributes->get(WireCall::class);
        if (!$wire instanceof WireProtocol || !$call instanceof WireCall
            || $call->operation->name !== (MessengerModuleManifest::PROJECT_WIRE_ROUTES[$request->getPathInfo()] ?? null)) {
            return new Response('', 403);
        }
        try {
            $result = $this->dispatch($call, $request->attributes->get(CellHttpTenantAdmission::SELECTION_ATTRIBUTE));
        } catch (WireReplayRace $race) {
            $result = $race->replay;
        } catch (WireError|DomainProblem|TenantBindingMismatchException|PDOException $error) {
            $failure = match (true) {
                $error instanceof WireError => $error,
                $error instanceof DomainProblem => new WireError($error->errorCode, $error->httpStatus(), 'Project command rejected.', $error->isRetryable()),
                $error instanceof TenantBindingMismatchException => self::denied(),
                default => match ($error->errorInfo[0] ?? null) {
                    '55P03', '23505', '23503' => new WireError('project_channel_conflict', 409, 'Project channel busy or changed.', true),
                    '42501' => self::denied(),
                    '57014' => new WireError('deadline_exceeded', 504, 'Project command timed out.', true),
                    default => throw $error,
                },
            };
            $result = $wire->failure($failure, $call->traceparent);
        }
        $reply = $wire->response($call, $result);

        return new Response($reply->body, $reply->status, $reply->headers + ['Cache-Control' => 'no-store']);
    }

    private function dispatch(WireCall $call, mixed $selection): WireResult
    {
        $identity = $call->context;
        if (!$selection instanceof Selection || $selection->identity?->namespace !== 'account'
            || $selection->identity->id !== $identity->accountId || ($binding = $selection->expectedBinding) === null
            || $binding->resourceRef !== 'account:'.$identity->accountId || $binding->incarnation !== $identity->incarnation
            || !$binding->routeRevision || $identity->issuerCell !== 'crm' || $identity->audienceCell !== 'messenger'
            || $identity->scopeMode !== ScopeMode::Scoped || !$identity->scopeId || !$identity->activeRoleId
            || !$identity->activeRoleSlug || min($identity->roleRevision, $identity->policyEpoch, $identity->orgEpoch, $identity->accessEpoch) < 1) {
            throw self::denied();
        }
        $body = $call->payload();
        if (!is_string($body->projectId ?? null) || !UuidV7::isValid($body->projectId)) {
            throw new WireError('invalid_project', 422, 'Invalid project ID.');
        }
        $ensure = $call->operation->name === EnsureProjectSpaceAction::OPERATION;
        if ($ensure) {
            if (count((array) $body) !== 3 || !is_string($body->title ?? null) || !is_array($body->memberUserIds ?? null)) {
                throw new WireError('invalid_project_space', 422, 'Invalid project channel input.');
            }
            // Entitlement lookup may use Redis. A restrictive fence must still work when the plan lapses.
            try {
                $grant = $this->tariff->requireFeature($identity->accountId, ValidateTariffEntitlementStage::MESSENGER, true, $identity->policyEpoch);
            } catch (\RuntimeException) {
                throw new WireError('entitlement_unavailable', 503, 'Messenger entitlement unavailable.', true);
            }
            if (!$grant->allowed || $grant->stale || $grant->policyEpoch !== $identity->policyEpoch) {
                throw self::denied();
            }
        } elseif (count((array) $body) !== 5 || !is_string($body->resourceId ?? null) || !UuidV7::isValid($body->resourceId)
            || !is_int($body->nextEpoch ?? null) || $body->nextEpoch < 1
            || !in_array($body->decision ?? null, ['archive', 'revoke', 'restrict'], true)
            || ($body->operationId ?? null) !== $call->operationId || $call->idempotencyKey !== $call->operationId) {
            throw new WireError('invalid_project_fence', 422, 'Invalid project fence.');
        }

        $scope = new ScopeContext(
            'flexcrm', $identity->accountId, $identity->incarnation, $identity->scopeId, ScopeMode::Scoped, [$identity->scopeId],
            $identity->actorId, $identity->activeRoleId, SchemaSearchPath::from(['messenger', 'notifications', 'integration', 'ext', 'pg_temp']),
            activeRoleSlug: $identity->activeRoleSlug, scopeGucNoun: 'company',
            binding: new TenantBindingExpectation($binding->resourceRef, $binding->incarnation, $binding->routeRevision),
            statementTimeoutMs: $call->deadline->statementTimeoutMs(),
        );

        return $this->transactions->run($scope, function (Connection $db) use ($call, $body, $identity, $ensure): WireResult {
            $journal = new WireCommandStore('messenger', 'msg_wire_commands', false);
            $journal->tryLock($db, $call);
            $replay = $journal->observeReplay($db, $call);
            if ($replay !== null) {
                if ($ensure) {
                    $channel = $this->channels->lockProject($identity->scopeId, $body->projectId);
                    if ($channel === null || $channel !== ($replay->data->channelId ?? null)) {
                        throw new WireError('project_channel_changed', 409, 'Project channel changed.');
                    }
                    $this->channels->confirmProject($identity->scopeId, $body->projectId, $channel, $body->memberUserIds);
                }
                $call->deadline->statementTimeoutMs();

                return $replay;
            }

            if ($ensure) {
                $ctx = new OperationContext(
                    'messenger',
                    SdkUuid::fromString($identity->accountId), SdkUuid::fromString($identity->scopeId), $identity->scopeMode->value,
                    [$identity->scopeId], SdkUuid::fromString($identity->actorId), SdkUuid::fromString($identity->activeRoleId),
                    null, [], $identity->policyEpoch, SdkUuid::fromString($call->operationId), $call->idempotencyKey,
                    $call->traceparent, hrtime(true) + $call->deadline->remainingMs() * 1_000_000, 'wire', $identity->issuerCell,
                );
                $receipt = $this->ensure->execute(new EnsureProjectSpaceInput($body->projectId, $body->title, $body->memberUserIds), $ctx);
            } else {
                $this->channels->advanceProjectFence($identity->scopeId, $body->projectId, $body->resourceId,
                    $body->nextEpoch, $body->decision === 'archive');
                $receipt = (object) [
                    'projectId' => $body->projectId, 'resourceId' => $body->resourceId,
                    'appliedEpoch' => $body->nextEpoch, 'operationId' => $call->operationId,
                ];
            }
            $result = WireResult::applied((object) (array) $receipt);
            $journal->remember($db, $call, $result);
            $call->deadline->statementTimeoutMs();

            return $result;
        });
    }

    private static function denied(): WireError
    {
        return new WireError('project_command_denied', 403, 'A verified CRM project command is required.');
    }
}
