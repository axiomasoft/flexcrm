<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\SocKit;

use SocKit\Actors\Data\ActorContext;
use SocKit\Support\Data\CommandNamespace;
use Throwable;

/**
 * Policy for interpreting Posts::lookup() outcomes during publication recovery.
 * Confirmed absence of a receipt for the exact same actor and namespace permits retry;
 * read failures or scope mismatches are never treated as absence.
 */
final readonly class FeedPublicationMissingReceiptPolicy
{
    public function allowsRetryOnMissingReceipt(
        ActorContext $expectedActor,
        ActorContext $actualActor,
        CommandNamespace $expectedNamespace,
        CommandNamespace $actualNamespace,
        ?Throwable $lookupError = null,
    ): bool {
        if ($lookupError !== null) {
            return false;
        }

        return $expectedActor == $actualActor
            && $expectedNamespace->value() === $actualNamespace->value();
    }
}
