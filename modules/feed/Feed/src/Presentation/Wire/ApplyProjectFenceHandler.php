<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Presentation\Wire;

use FlexChassis\Kernel\Database\TenantBindingMismatchException;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Identifiers\UuidV7 as WireUuid;
use FlexChassis\Kernel\Json\JcsDigest;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\{SchemaSearchPath, ScopeContext, ScopeMode, TenantBindingExpectation};
use FlexChassis\Runtime\Tenancy\CellHttpTenantAdmission;
use FlexChassis\Wire\Server\{WireCall, WireCommandStore, WireReplayRace};
use FlexChassis\Wire\{WireError, WireOperation, WireProtocol, WireRequest, WireResult};
use FlexCrm\Modules\Feed\Application\Actions\EnsureProjectFeedGroupAction;
use FlexCrm\Modules\Feed\Application\Dto\EnsureProjectFeedGroupInput;
use FlexCrm\Modules\Feed\Contracts\{FeedGroupStorage, FeedUuid};
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use FlexCrm\Modules\Feed\FeedModuleManifest;
use FlexCrm\Modules\Feed\Infrastructure\Repositories\{FeedDatabase, PgProjectGroupScopeRepository};
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use PDOException;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Data\Context\Selection;

/** Signed Projects commands share the Feed cell's command journal and one tenant transaction. */
final readonly class ApplyProjectFenceHandler
{
    public const string PATH = '/internal/v1/feed/projects/fence';
    public const string OPERATION = 'feed.projects.fence';

    public function __construct(
        private FeedDatabase $database,
        private FeedGroupStorage $groups,
        private PgProjectGroupScopeRepository $projects,
        private TariffGatePort $tariff,
    ) {}

    public function __invoke(Request $request): Response
    {
        $wire = $request->attributes->get(WireProtocol::class);
        $path = $request->getPathInfo();
        $name = FeedModuleManifest::PROJECT_WIRE_ROUTES[$path] ?? null;
        if (!$wire instanceof WireProtocol || $name === null) {
            return new Response('', 403);
        }
        $raw = new WireRequest($request->method(), $path, $request->headers->all(), $request->getContent());
        try {
            $call = $wire->verifyRequest($raw, new WireOperation($name, 'POST', $path));
            $result = $this->dispatch($call, $request->attributes->get(CellHttpTenantAdmission::SELECTION_ATTRIBUTE));
        } catch (WireReplayRace $race) {
            $result = $race->replay;
        } catch (WireError|DomainProblem|TenantBindingMismatchException|PDOException $error) {
            $failure = match (true) {
                $error instanceof WireError => $error,
                $error instanceof DomainProblem => new WireError($error->errorCode, $error->httpStatus(), 'Project command rejected.', $error->isRetryable()),
                $error instanceof TenantBindingMismatchException => new WireError('feed.invalid_binding', 403, 'Invalid binding.'),
                default => match ($error->errorInfo[0] ?? null) {
                    '55P03', '23505', '23514' => new WireError('feed.project_conflict', 409, 'Project command conflict.', true),
                    '42501' => new WireError('feed.project_denied', 403, 'Project command denied.'),
                    '57014' => new WireError('feed.project_timeout', 504, 'Project deadline exceeded.', true),
                    default => throw $error, // A lost commit acknowledgement must remain unknown.
                },
            };
            $reply = $wire->rejectRequest($raw, $failure);

            return new Response($reply->body, $reply->status, $reply->headers);
        }
        $reply = $wire->response($call, $result);

        return new Response($reply->body, $reply->status, $reply->headers);
    }

    private function dispatch(WireCall $call, mixed $selection): WireResult
    {
        $actor = $call->context;
        if (!$selection instanceof Selection || $selection->identity?->namespace !== 'account'
            || $selection->identity->id !== $actor->accountId || ($binding = $selection->expectedBinding) === null
            || $binding->incarnation !== $actor->incarnation || $actor->issuerCell !== 'crm' || $actor->audienceCell !== 'feed'
            || $actor->scopeMode !== ScopeMode::Scoped || $actor->scopeId === null || $actor->activeRoleId === null
            || min($actor->accessEpoch, $actor->policyEpoch, $actor->orgEpoch, $actor->roleRevision) < 1) {
            throw new WireError('feed.project_denied', 403, 'Verified CRM owner command required.');
        }
        $scope = PgProjectGroupScopeRepository::bound(new ScopeContext(
            'flexcrm', $actor->accountId, $actor->incarnation, $actor->scopeId, ScopeMode::Scoped, [$actor->scopeId],
            $actor->actorId, $actor->activeRoleId, SchemaSearchPath::from(['feed', 'audit', 'integration', 'ext', 'pg_temp']),
            activeRoleSlug: $actor->activeRoleSlug, scopeGucNoun: 'company',
            binding: new TenantBindingExpectation($binding->resourceRef, $binding->incarnation, $binding->routeRevision),
        ));
        $body = $call->payload();
        $input = null;
        $limit = null;
        if ($call->operation->name === EnsureProjectFeedGroupAction::OPERATION) {
            if (count((array) $body) !== 4 || !is_string($body->projectId ?? null) || !is_string($body->name ?? null)
                || !is_array($body->initialMemberIds ?? null) || !is_int($body->aclEpoch ?? null)) {
                throw new WireError('feed.invalid_project_group', 422, 'Invalid project group.');
            }
            $input = new EnsureProjectFeedGroupInput($body->projectId, $body->name, $body->initialMemberIds, $body->aclEpoch);
            try {
                $grant = $this->tariff->requireFeature($actor->accountId, 'soc.feed.enabled', true, $actor->policyEpoch);
                $limit = $this->tariff->limitFor($actor->accountId, 'soc.groups_max', true, $actor->policyEpoch);
            } catch (\RuntimeException) {
                throw new WireError('feed.project_entitlement_unavailable', 503, 'Feed entitlement unavailable.', true);
            }
            if (!$grant->allowed || $grant->stale || $grant->policyEpoch !== $actor->policyEpoch) {
                throw new WireError('feed.project_entitlement_denied', 403, 'Current Feed entitlement required.');
            }
        } elseif (count((array) $body) !== 5 || !is_string($body->projectId ?? null) || !FeedUuid::isCanonicalLower($body->projectId)
            || !is_string($body->resourceId ?? null) || !WireUuid::isValid($body->resourceId)
            || !is_int($body->nextEpoch ?? null) || $body->nextEpoch < 1
            || !in_array($body->decision ?? null, ['archive', 'revoke', 'restrict'], true)
            || ($body->operationId ?? null) !== $call->operationId || $call->operationId !== $call->idempotencyKey) {
            throw new WireError('feed.invalid_project_fence', 422, 'Invalid project fence.');
        }

        $scope = $scope->withStatementTimeoutMs($call->deadline->statementTimeoutMs());
        $access = new FeedAccess($scope, $input === null ? [] : ['wire.feed.ensure_group']);
        $journal = new WireCommandStore('audit', 'sys_audit_wire_commands', false);

        return $this->database->run($scope,
            function (Connection $db) use ($journal, $call, $body, $input, $access, $limit): WireResult {
                $journal->tryLock($db, $call);
                $replay = $journal->observeReplay($db, $call);
                // A receipt can outlive its ACL epoch. Reconfirm the current owner row under lock.
                if ($replay !== null && $input !== null) {
                    $group = $this->projects->lockEnsure($access, $input->projectId);
                    if ($group === null || $group !== ($replay->data->groupId ?? null)) {
                        throw new WireError('feed.project_group_unconfirmed', 409, 'Project group changed.');
                    }
                    $this->projects->bind($access, $input->projectId, $group, $input->aclEpoch);
                } elseif ($input === null) {
                    $receipt = $this->projects->applyFence($access, $body->projectId, $body->resourceId, $body->nextEpoch,
                        $body->decision, $call->operationId, substr($call->inputHash->value, strlen(JcsDigest::PREFIX)));
                } else {
                    $actor = $call->context;
                    $ctx = new OperationContext(
                        UuidV7::fromString($actor->accountId), UuidV7::fromString($actor->scopeId), $actor->scopeMode->value,
                        [$actor->scopeId], UuidV7::fromString($actor->actorId), UuidV7::fromString($actor->activeRoleId),
                        null, [], $actor->policyEpoch, UuidV7::fromString($call->operationId), $call->idempotencyKey,
                        $call->traceparent, hrtime(true) + $call->deadline->remainingMs() * 1_000_000, 'wire', $actor->issuerCell,
                    );
                    $receipt = (array) (new EnsureProjectFeedGroupAction($this->groups, $access, $limit))->execute($input, $ctx);
                }
                if ($replay !== null) {
                    $call->deadline->statementTimeoutMs();

                    return $replay;
                }
                $result = WireResult::applied((object) $receipt);
                $journal->remember($db, $call, $result);
                $call->deadline->statementTimeoutMs();

                return $result;
            });
    }
}
