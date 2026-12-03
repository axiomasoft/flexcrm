<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Domain\Contracts;

use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Platform-neutral handler for wakeup intents dispatched from `WakeupDispatcher::dispatchFromCursor()`.
 */
interface WakeupIntentHandler
{
    public function supports(string $wakeupType): bool;

    public function handle(
        WakeupIntent $intent,
        string $dispatchId,
        OperationContext $ctx,
    ): void;
}
