<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\SocKit;

use SocKit\Actors\Data\ActorContext;
use SocKit\Audience\Data\AuthorizationDecision;
use SocKit\Operations\Data\OperationHandle;
use SocKit\Posts\Contracts\MediaResolver;
use SocKit\Posts\Data\MediaReference;
use SocKit\Surfaces\Contracts\{TargetResolver, TargetWriteFence};
use SocKit\Surfaces\Data\{SurfaceRef, TargetRef, TargetResolution};
use SocKit\Configuration\Exceptions\ProviderUnavailableException;

final class SocKitResourceAuthority implements MediaResolver, TargetResolver, TargetWriteFence
{
    public function associate(OperationHandle $handle, MediaReference $media): AuthorizationDecision
    {
        return AuthorizationDecision::deny('verified feed media association unavailable');
    }

    public function resolve(ActorContext $actor, SurfaceRef $surface, TargetRef $target): TargetResolution
    {
        throw new ProviderUnavailableException('Verified feed target authority unavailable.');
    }

    public function recheck(OperationHandle $handle, TargetResolution $resolved): AuthorizationDecision
    {
        return AuthorizationDecision::deny('verified feed target fence unavailable');
    }
}
