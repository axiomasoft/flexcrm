<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Services\EntityDiscussions;

use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityAclAuthority;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityAclCache;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityCapabilityVerifier;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityAccessDecision;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityChannel;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\Domain\MessengerProblem;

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
            throw new MessengerProblem(503, 'acl_authority_unavailable');
        }
        if ($channel !== null && $epochs !== null && $epochs[1] === $channel->aclVersion && $decision->archived !== true) {
            $this->cache->storeDecision($access, $entity, $epochs[0], $epochs[1], $channel->aclVersion, $decision->allowed);
        }
        $this->requireAllowed($decision);
        if ($decision->archived === true) {
            throw new MessengerProblem(409, 'entity_archived');
        }
        if ($channel === null && $decision->archived !== false) {
            throw new MessengerProblem(503, 'acl_authority_unavailable');
        }

        return $decision;
    }

    private function requireAllowed(EntityAccessDecision $decision): EntityAccessDecision
    {
        if (!$decision->allowed) {
            throw new MessengerProblem(403, 'entity_access_denied');
        }

        return $decision;
    }
}
