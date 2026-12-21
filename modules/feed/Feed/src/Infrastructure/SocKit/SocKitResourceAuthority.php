<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\SocKit;

use Illuminate\Database\DatabaseManager;
use SocKit\Actors\Data\ActorContext;
use SocKit\Audience\Data\AuthorizationDecision;
use SocKit\Configuration\Exceptions\ProviderUnavailableException;
use SocKit\Operations\Data\OperationHandle;
use SocKit\Posts\Contracts\MediaResolver;
use SocKit\Posts\Data\MediaReference;
use SocKit\Support\Data\Revision;
use SocKit\Surfaces\Contracts\{TargetResolver, TargetWriteFence};
use SocKit\Surfaces\Data\{SurfaceRef, TargetRef, TargetResolution};
use SocKit\Surfaces\Enums\TargetLifecycle;

final readonly class SocKitResourceAuthority implements MediaResolver, TargetResolver, TargetWriteFence
{
    public function __construct(
        private SocKitAudience $audience,
        private DatabaseManager $database,
    ) {}

    public function associate(OperationHandle $handle, MediaReference $media): AuthorizationDecision
    {
        return AuthorizationDecision::deny('verified feed media association unavailable');
    }

    public function resolve(ActorContext $actor, SurfaceRef $surface, TargetRef $target): TargetResolution
    {
        if ($surface->panel->value !== FeedPanelProvider::ID
            || !$target->host->equals($surface->host)
            || !$target->incarnation->equals($surface->incarnation)) {
            throw new ProviderUnavailableException('Verified feed target authority mismatch.');
        }

        $verdict = $this->audience->admit($actor, $surface);
        if (!$verdict->canRead()) {
            throw new ProviderUnavailableException('Verified feed target authority denied.');
        }

        return new TargetResolution(
            surface: $surface,
            target: $target,
            installation: $actor->installation,
            read: $verdict,
            write: $verdict,
            lifecycle: TargetLifecycle::Live,
            privacyRevision: new Revision(1),
            generation: (string) ($actor->generation ?? '1'),
        );
    }

    public function recheck(OperationHandle $handle, TargetResolution $resolved): AuthorizationDecision
    {
        $db = $this->database->connection('pgsql');
        if ($db->transactionLevel() !== 1) {
            return AuthorizationDecision::unknown('Target write fence requires an active owner transaction.');
        }
        if (!$resolved->surface->equals($handle->surface)
            || !$resolved->target->host->equals($handle->surface->host)
            || !$resolved->target->incarnation->equals($handle->surface->incarnation)
            || $resolved->installation->id !== $handle->actor->installation->id) {
            return AuthorizationDecision::deny('Target write fence mismatch.');
        }
        if ($resolved->lifecycle !== TargetLifecycle::Live || !$resolved->write->canWrite()) {
            return AuthorizationDecision::deny('Target is not writable.');
        }

        return AuthorizationDecision::allow('Verified feed target fence confirmed.');
    }
}
