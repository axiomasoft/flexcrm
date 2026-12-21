<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\SocKit;

use FlexCrm\Modules\Feed\Application\Ports\FeedEntitlements;
use SocKit\Audience\Contracts\ActionAuthorizer;
use SocKit\Audience\Data\{ActionRequest, AuthorizationDecision};

final readonly class TariffGatedActionAuthorizer implements ActionAuthorizer
{
    public function __construct(
        private SocKitActionAuthorizer $inner,
        private SocKitActor $actors,
        private FeedEntitlements $entitlements,
    ) {}

    public function exemptsSuperAdmin(): bool
    {
        return false;
    }

    public function decide(ActionRequest $request): AuthorizationDecision
    {
        $delegated = $this->actors->reading() || $this->actors->publishing() || $this->actors->provisioning();
        if ($request->action !== 'sockit.events.deliver' || $delegated) {
            try {
                $access = $this->actors->access();
                if ($delegated && $request->actor->generation !== $access->scope->activeRoleId) {
                    return AuthorizationDecision::deny('role_mismatch');
                }
                $this->entitlements->requireFeature($access, 'soc.feed.enabled');
            } catch (\RuntimeException) {
                return AuthorizationDecision::deny('tariff_feature_disabled');
            }
        }

        return $this->inner->decide($request);
    }
}
