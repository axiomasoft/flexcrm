<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\SocKit;

use Closure;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Wire\Client\{WireDeadlineBudget, WireDeadlineClass};
use FlexCrm\Modules\Feed\Contracts\FeedUuid;
use FlexCrm\Modules\Feed\Infrastructure\Repositories\{FeedDatabase, PgProjectGroupScopeRepository};
use FlexCrm\Modules\Feed\Infrastructure\Wire\ReadProjectWriteScopeClient;
use FlexCrm\Modules\Feed\Presentation\Http\FeedPrincipal;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use SocKit\Actors\Enums\ContextProvenance;
use SocKit\Audience\Contracts\ActionAuthorizer;
use SocKit\Audience\Data\{ActionRequest, AudienceSpec, AuthorizationDecision, GroupRef};
use SocKit\Operations\Contracts\MutationAuthorityFence;
use SocKit\Operations\Data\{MutationRequest, OperationHandle};
use SocKit\Surfaces\Data\TargetRef;
use Symfony\Component\HttpFoundation\Response;

final class FeedMutationAuthorityFence implements MutationAuthorityFence
{
    /** @var null|array{handle:OperationHandle,request:MutationRequest,generation:string,db:\Illuminate\Database\Connection,
     *     pdo:\PDO,access:\FlexCrm\Modules\Feed\Domain\FeedAccess,group:string,membership:object,version:?int,deadline:WireDeadlineBudget} */
    private ?array $pending = null;

    public function __construct(
        private readonly SocKitActor $actors,
        private readonly DatabaseManager $manager,
        private readonly FeedDatabase $database,
        private readonly PgProjectGroupScopeRepository $projects,
        private readonly ReadProjectWriteScopeClient $authority,
        private readonly TariffGatePort $tariff,
        private readonly ActionAuthorizer $authorizer,
        private readonly FeedPrincipal $principal,
    ) {}

    /** Until F5.1 there is no qualified host projection or delegated publication. */
    public function handle(Request $request, Closure $next): Response
    {
        foreach (['groupId', 'group_id'] as $alias) {
            if ($request->has($alias)) {
                if ($request->input('surface', 'group.feed') !== 'group.feed'
                    || $request->input('target_id', $request->input($alias)) !== $request->input($alias)) {
                    return new Response('', 403);
                }
                $request->merge(['surface' => 'group.feed', 'target_id' => $request->input($alias)]);
            }
        }
        if ($request->input('surface') === 'group.feed') {
            $access = $this->principal->resolve($request);
            $group = $request->input('target_id');
            if ($access->scope->scopeMode !== ScopeMode::Scoped || !is_string($group) || !FeedUuid::isCanonicalLower($group)) {
                return new Response('', 403);
            }
            $membership = $this->database->run($access->scope, fn () => $this->projects->membership($access, $group));
            if ($membership === null || $membership->project_id !== null) {
                return new Response('', 403);
            }
        }

        return $next($request);
    }

    public function capture(OperationHandle $handle, MutationRequest $request): string
    {
        $this->pending = null;
        $deadline = WireDeadlineBudget::start(WireDeadlineClass::Standard->value);
        $db = $this->manager->connection('pgsql');
        $actor = $handle->actor;
        $access = $this->actors->access();
        $surface = $handle->surface;
        if ($db->transactionLevel() !== 0 || $db->getConfig('username') !== 'feed_runtime'
            || $actor->provenance !== ContextProvenance::Http || $actor->onBehalfOf !== null
            || $actor != $this->actors->current() || $this->actors->reading()
            || $actor->installation->id !== $access->accountId() || $actor->actor?->id !== $access->actorId()
            || $actor->generation !== $access->scope->activeRoleId
            || $request->action !== 'posts.create' || $request->intent !== 'publish' || !$request->safety->isAllowed()
            || $request->subject->key !== 'posts.owner' || $request->generation !== 'posts.v1'
            || $request->resource !== null || $request->subject->author !== null
            || $request->subject->installation != $actor->installation || !$request->subject->surface->equals($surface)
            || $request->subject->spec != AudienceSpec::direct($actor->actor) || $request->subject->surfaceArchived
            || $request->target != new TargetRef($surface->host, $surface->incarnation)) {
            return '';
        }
        $access->require('soc.post.publish_company');
        $group = GroupSurfaceProvider::identify($surface, $access->companyId());
        if ($group === null) {
            // The currently installed owner runner only proves surface reads for other kinds.
            $this->authorizer->decide(new ActionRequest($actor, $request->action, $surface))->requireAllowed();

            return '';
        }
        if ($access->scope->scopeMode !== ScopeMode::Scoped || $access->scope->visibleScopeIds !== [$access->companyId()]
            || $request->proposedAudience != AudienceSpec::group(new GroupRef($group))) {
            return '';
        }
        $membership = $this->database->run($access->scope, fn () => $this->projects->membership($access, $group));
        if ($membership === null || $membership->write_state === 'archived') {
            return '';
        }
        $epoch = $access->wireClaims['policy_epoch'] ?? null;
        if (!is_int($epoch) || $epoch < 1) {
            return '';
        }
        $entitlement = $this->tariff->requireFeature($access->accountId(), 'soc.feed.enabled', true, $epoch);
        if (!$entitlement->allowed || $entitlement->stale || $entitlement->policyEpoch !== $epoch) {
            return '';
        }

        $version = null;
        if ($membership->project_id !== null) {
            $version = $this->authority->authorize($access, $membership->project_id, $group, $membership->acl_epoch,
                'project.feed.publish', $deadline);
        } else {
            $this->authorizer->decide(new ActionRequest($actor, $request->action, $surface))->requireAllowed();
        }
        $generation = bin2hex(random_bytes(32));
        $pdo = $db->getRawPdo();
        $this->pending = compact('handle', 'request', 'generation', 'db', 'pdo', 'access', 'group', 'membership', 'version', 'deadline');

        return $generation;
    }

    public function recheck(OperationHandle $handle, MutationRequest $request, string $generation): AuthorizationDecision
    {
        $grant = $this->pending;
        $this->pending = null;
        $unknown = AuthorizationDecision::unknown('Missing or expired local publication authority');
        if ($grant === null || $handle !== $grant['handle'] || $request !== $grant['request']
            || !hash_equals($grant['generation'], $generation) || $grant['deadline']->remainingMs() < 1) {
            return $unknown;
        }

        try {
            $db = $this->database->connection();
            if ($grant['db'] !== $db || $grant['pdo'] !== $db->getRawPdo() || $db->transactionLevel() !== 1) {
                return $unknown;
            }
            $membership = $grant['membership'];
            if ($membership->project_id !== null) {
                if ($grant['version'] < 1) {
                    return $unknown;
                }
                $this->projects->lockWrite($grant['access'], $membership->project_id, $grant['group'], $membership->acl_epoch);
            }
            if ($this->projects->membership($grant['access'], $grant['group'], true) != $membership) {
                return AuthorizationDecision::deny('Feed membership or project changed');
            }

            return $grant['deadline']->remainingMs() > 0
                ? AuthorizationDecision::allow('Local group and publication authority locked') : $unknown;
        } catch (\PDOException $error) {
            return ($error->errorInfo[0] ?? null) === '42501'
                ? AuthorizationDecision::deny('Project permission revoked') : $unknown;
        } catch (\Throwable) {
            return $unknown;
        }
    }
}
