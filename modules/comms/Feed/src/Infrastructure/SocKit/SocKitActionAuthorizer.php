<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\SocKit;

use FlexCrm\Modules\Feed\Application\Ports\FeedEntitlements;
use FlexCrm\Modules\Feed\Contracts\FeedProblem;
use SocKit\Actors\Enums\ContextProvenance;
use SocKit\Actors\Exceptions\UnresolvedActorException;
use SocKit\Audience\Contracts\ActionAuthorizer;
use SocKit\Audience\Data\{ActionRequest, AuthorizationDecision};

final readonly class SocKitActionAuthorizer implements ActionAuthorizer
{
    public function __construct(
        private SocKitActor $actors,
        private SocKitAudience $audience,
        private FeedEntitlements $entitlements,
    ) {}

    public function decide(ActionRequest $request): AuthorizationDecision
    {
        $denied = AuthorizationDecision::deny('unverified feed action');
        try {
            if ($request->action === 'sockit.events.deliver') {
                if ($request->actor->provenance !== ContextProvenance::Worker || $request->actor->actor === null) {
                    return $denied;
                }
                $worker = $this->actors->reResolve($request->actor->actor, ContextProvenance::Worker);

                return $request->actor == $worker && $this->actors->workerCanDeliver($worker, $request->surface)
                    ? AuthorizationDecision::allow('verified feed worker')
                    : $denied;
            }
            if ($request->actor != $this->actors->current() || !$this->audience->admit($request->actor, $request->surface)->canWrite()) {
                return $denied;
            }
            $access = $this->actors->access();
            $this->entitlements->requireFeature($access, 'soc.feed.enabled');
            if ($request->action === 'posts.read') {
                return AuthorizationDecision::allow('admitted feed reader');
            }
            if ($request->action !== 'posts.create') {
                return $denied;
            }
            $access->require('soc.post.publish_company');
            if ($request->surface->host->type === 'holding') {
                $access->require('soc.post.publish_holding');
            }

            return AuthorizationDecision::allow('admitted feed publisher');
        } catch (FeedProblem | UnresolvedActorException) {
            return $denied;
        }
    }
}
