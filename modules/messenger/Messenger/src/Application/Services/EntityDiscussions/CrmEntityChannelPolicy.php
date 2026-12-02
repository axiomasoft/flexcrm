<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Services\EntityDiscussions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityAclAuthority;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityAclCache;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityCapabilityVerifier;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityAccessDecision;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityChannel;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;

final readonly class CrmEntityChannelPolicy
{
    public function __construct(
        private EntityAclAuthority $authority,
        private EntityAclCache $cache,
        private EntityCapabilityVerifier $capabilities,
    ) {}

    public function authorize(MessengerAccess $access, EntityReference $entity, ?EntityChannel $channel, ?string $cap): EntityAccessDecision
    {
        $epochs = $channel === null ? null : $this->cache->epochs($access, $entity);
        if ($channel !== null && $epochs !== null) {
            [$userEpoch, $entityEpoch] = $epochs;
            if ($entityEpoch === $channel->aclVersion) {
                if ($cap !== null && $this->capabilities->allows($cap, $access, $entity, $userEpoch, $channel->aclVersion)) {
                    return new EntityAccessDecision(true);
                }
                $cached = $this->cache->decision($access, $entity, $userEpoch, $entityEpoch, $channel->aclVersion);
                if ($cached !== null) {
                    return $this->requireAllowed(new EntityAccessDecision($cached));
                }
            }
        }

        $started = hrtime(true);
        $decision = $this->authority->evaluate($access, $entity, provisioning: $channel === null);
        if (hrtime(true) - $started > 150_000_000) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.acl_authority_unavailable', 'ACL authority deadline exceeded.');
        }
        if ($channel !== null && $epochs !== null && $epochs[1] === $channel->aclVersion && $decision->archived !== true) {
            $this->cache->storeDecision($access, $entity, $epochs[0], $epochs[1], $channel->aclVersion, $decision->allowed);
        }
        $this->requireAllowed($decision);
        if ($decision->archived === true) {
            throw new DomainProblem(ProblemCategory::Conflict, 'messenger.entity_archived', 'Entity discussion is archived.');
        }
        if ($channel === null && $decision->archived !== false) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.acl_authority_unavailable', 'ACL authority lifecycle evidence missing.');
        }

        return $decision;
    }

    private function requireAllowed(EntityAccessDecision $decision): EntityAccessDecision
    {
        if (!$decision->allowed) {
            throw new DomainProblem(ProblemCategory::Authorization, 'messenger.entity_access_denied', 'Entity access denied.');
        }

        return $decision;
    }
}
