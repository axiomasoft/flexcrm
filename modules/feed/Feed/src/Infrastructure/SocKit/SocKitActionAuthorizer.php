<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\SocKit;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Feed\Application\Ports\FeedEntitlements;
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
            if ($this->actors->provisioning() || $request->action === 'sockit.surfaces.create') {
                if ($request->action !== 'sockit.surfaces.create'
                    || !$this->actors->canProvisionSurface($request->actor, $request->surface)
                    || !$this->audience->admit($request->actor, $request->surface)->canWrite()) {
                    return $denied;
                }
                $access = $this->actors->access();
                $this->entitlements->requireFeature($access, 'soc.feed.enabled');
                $access->require('soc.post.publish_company');

                return AuthorizationDecision::allow('verified feed surface provisioner');
            }
            if ($this->actors->reading() || $request->action === 'sockit.surfaces.get') {
                if ($request->action !== 'sockit.surfaces.get' || $request->resource !== null || $request->author !== null
                    || !($this->actors->canReadSurface($request->actor, $request->surface)
                        || $this->actors->canPublishSurface($request->actor, $request->surface)
                        || $this->actors->canProvisionSurface($request->actor, $request->surface))
                    || !$this->audience->admit($request->actor, $request->surface)->canRead()) {
                    return $denied;
                }
                $this->entitlements->requireFeature($this->actors->access(), 'soc.feed.enabled');

                return AuthorizationDecision::allow('verified company surface reader');
            }
            if ($this->actors->publishing()) {
                if (!$this->actors->canPublishSurface($request->actor, $request->surface)
                    || !$this->audience->admit($request->actor, $request->surface)->canWrite()) {
                    return $denied;
                }
                $access = $this->actors->access();
                $this->entitlements->requireFeature($access, 'soc.feed.enabled');
                if ($request->action === 'posts.read') {
                    return AuthorizationDecision::allow('verified feed publisher reader');
                }
                if ($request->action !== 'posts.create') {
                    return $denied;
                }
                $access->require('soc.post.publish_company');
                if ($request->surface->host->type === 'holding') {
                    $access->require('soc.post.publish_holding');
                }

                return AuthorizationDecision::allow('verified feed publisher');
            }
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
        } catch (DomainProblem | UnresolvedActorException) {
            return $denied;
        }
    }
}
