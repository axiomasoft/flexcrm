<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\SocKit;

use FlexCrm\Modules\Feed\Application\Ports\FeedTransaction;
use FlexCrm\Modules\Feed\Contracts\FeedUuid;
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use FlexCrm\Modules\Feed\Infrastructure\Repositories\FeedDatabase;
use SocKit\Actors\Data\ActorContext;
use SocKit\Actors\Exceptions\UnresolvedActorException;
use SocKit\Audience\Contracts\{ContourResolver, GroupMembershipResolver, SurfaceAudiencePolicy};
use SocKit\Audience\Data\{AudienceSpec, AudienceVerdict, AuthorizationDecision, GroupRef};
use SocKit\Audience\Enums\{ContourMembership, Scope};
use SocKit\Support\Data\HostEntityRef;
use SocKit\Surfaces\Data\SurfaceRef;

final readonly class SocKitAudience implements ContourResolver, GroupMembershipResolver, SurfaceAudiencePolicy
{
    public function __construct(
        private SocKitActor $actors,
        private FeedTransaction $transaction,
        private FeedDatabase $database,
    ) {}

    public function membership(ActorContext $actor, string $level, HostEntityRef $contour): ContourMembership
    {
        $access = $this->access($actor);
        $allowed = $access !== null && $level === $contour->type && match ($level) {
            'company' => in_array($contour->value, $access->scope->visibleScopeIds, true),
            'holding' => $access->isHoldingAll() && $contour->value === $access->accountId(),
            'department' => $this->isDepartmentMember($access, $contour->value),
            default => false,
        };

        return $allowed ? ContourMembership::Live : ContourMembership::None;
    }

    public function enclosing(HostEntityRef $contour, string $level): ?HostEntityRef
    {
        return null;
    }

    public function isMember(ActorContext $actor, GroupRef $group): bool
    {
        $access = $this->access($actor);
        if ($access === null || !FeedUuid::isCanonicalLower($group->value)) {
            return false;
        }

        return $this->transaction->run($access->scope, fn (): bool => $this->database->connection()->scalar(
            "SELECT feed.can_read_feed_audience_v1(?::uuid, 'group.feed', NULL, ?::uuid)",
            [$access->companyId(), $group->value],
            false,
        ) === true);
    }

    public function admit(ActorContext $viewer, SurfaceRef $surface): AudienceVerdict
    {
        if ($surface->panel->value !== FeedPanelProvider::ID) {
            return AudienceVerdict::deny('audience.denied.outside_surface');
        }
        $host = $surface->host;
        $allowed = match ($surface->kind->value) {
            'flexcrm.company-feed', 'flexcrm.announcements' => $this->membership($viewer, 'company', $host) === ContourMembership::Live,
            'flexcrm.holding-feed' => $this->membership($viewer, 'holding', $host) === ContourMembership::Live,
            'flexcrm.department-feed' => $this->membership($viewer, 'department', $host) === ContourMembership::Live,
            'flexcrm.group-feed' => $host->type === 'group'
                && ($access = $this->access($viewer)) !== null
                && str_starts_with($host->value, $access->companyId().':')
                && FeedUuid::isCanonicalLower($group = substr($host->value, 37))
                && $this->isMember($viewer, new GroupRef($group)),
            default => false,
        };

        return $allowed ? AudienceVerdict::allow('audience.allowed.contour_live') : AudienceVerdict::deny('audience.denied.outside_surface');
    }

    public function contains(ActorContext $actor, SurfaceRef $surface, AudienceSpec $proposed): AuthorizationDecision
    {
        $contained = match ($proposed->scope) {
            Scope::Contour => $proposed->contour?->equals($surface->host)
                && $proposed->contourLevel === $surface->host->type,
            Scope::Direct => count($proposed->actors) === 1 && $actor->sameActor($proposed->actors[0]),
            Scope::Group => $surface->host->type === 'group'
                && $proposed->group?->value === substr($surface->host->value, 37),
            default => false,
        };

        return $contained && $this->admit($actor, $surface)->canWrite()
            ? AuthorizationDecision::allow('verified feed audience')
            : AuthorizationDecision::deny('unverified feed audience');
    }

    private function isDepartmentMember(FeedAccess $access, string $departmentId): bool
    {
        $path = $this->actors->departmentPath();
        if ($path === null || !FeedUuid::isCanonicalLower($departmentId)) {
            return false;
        }

        return $this->transaction->run($access->scope, fn (): bool => $this->database->connection()->scalar(
            "SELECT feed.feed_department_matches_v1(?::uuid, ?::uuid, ?::ext.ltree) AND feed.can_read_feed_audience_v1(?::uuid, 'dept.feed', ?::ext.ltree, NULL)",
            [$access->companyId(), $departmentId, $path, $access->companyId(), $path],
            false,
        ) === true);
    }

    private function access(ActorContext $actor): ?FeedAccess
    {
        try {
            return $actor == $this->actors->current() ? $this->actors->access() : null;
        } catch (UnresolvedActorException) {
            return null;
        }
    }
}
